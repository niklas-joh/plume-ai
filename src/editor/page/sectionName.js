import { toPlainText } from '../../shared/toPlainText';

/**
 * The first heading in a block, to name its section by: it is what the person
 * sees on the page.
 *
 * @param {Object} block Block.
 * @return {string} Its words, or ''.
 */
export default function sectionName( block ) {
	if ( 'core/heading' === block.name ) {
		return toPlainText( String( block.attributes.content ?? '' ) );
	}
	for ( const inner of block.innerBlocks ) {
		const found = sectionName( inner );
		if ( found ) {
			return found;
		}
	}
	return '';
}
