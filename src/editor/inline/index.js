import { addFilter } from '@wordpress/hooks';
import { createHigherOrderComponent } from '@wordpress/compose';
import { ADAPTERS } from './blockAdapters';
import InlineRewrite from './InlineRewrite';

/**
 * Adds Ask Plume to the toolbar of paragraphs, headings and lists.
 *
 * Other blocks, and every block when the `plume_inline_rewrite` filter turned
 * the feature off (`plumeData.inlineRewrite === false`), render unchanged. The
 * flag is read at render time so the PHP filter decides.
 */
export const withInlineRewrite = createHigherOrderComponent(
	( BlockEdit ) =>
		function PlumeInlineRewrite( props ) {
			if (
				! ADAPTERS[ props.name ] ||
				window.plumeData?.inlineRewrite === false
			) {
				return <BlockEdit { ...props } />;
			}
			return (
				<InlineRewrite BlockEdit={ BlockEdit } blockProps={ props } />
			);
		},
	'withInlineRewrite'
);

addFilter( 'editor.BlockEdit', 'plume/inline-rewrite', withInlineRewrite );
