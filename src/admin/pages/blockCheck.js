import { getBlockType, parse } from '@wordpress/blocks';
// eslint-disable-next-line import/no-unresolved -- WordPress provides it; the build leaves it out.
import { registerCoreBlocks } from '@wordpress/block-library';

/**
 * The blocks of a page that the editor would not open cleanly.
 *
 * @param {Array} blocks Parsed blocks.
 * @return {string[]} One key per block: its name and its own HTML.
 */
function faults( blocks ) {
	return blocks.flatMap( ( block ) => [
		...( block.isValid
			? []
			: [ `${ block.name }\n${ block.originalContent }` ] ),
		...faults( block.innerBlocks ),
	] );
}

/**
 * Whether a change would leave a block the editor cannot open cleanly.
 * Faults the page already has are passed over.
 *
 * @param {string} current  Page content as it is.
 * @param {string} proposed Page content with the change.
 * @return {boolean} True when the change brings a new fault.
 */
export function bringsNewFault( current, proposed ) {
	// Another plugin may have registered a block of its own on this screen.
	if ( ! getBlockType( 'core/paragraph' ) ) {
		registerCoreBlocks();
	}
	const known = faults( parse( current ) );

	// Each fault the page had excuses one fault after the change, not every copy of it.
	return faults( parse( proposed ) ).some( ( fault ) => {
		const at = known.indexOf( fault );
		if ( at < 0 ) {
			return true;
		}
		known.splice( at, 1 );
		return false;
	} );
}
