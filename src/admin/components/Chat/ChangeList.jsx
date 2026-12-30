import { useMemo } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { computeDiff } from '../../../shared/diff/computeDiff';
import InlineDiff from '../../../shared/diff/InlineDiff';
import PlanChanges from './PlanChanges';
import ReviewLength from './ReviewLength';

/**
 * Everything applying a change would save, named in one line that opens to the rest.
 *
 * It starts open when the page beside the chat cannot show all of it: a field,
 * words or a part removed or moved, a link or picture added, or formatting only.
 *
 * @example
 * <ChangeList preview={ preview } isDrawn />
 *
 * @param {Object}  props
 * @param {Object}  props.preview The plan preview of an update.
 * @param {boolean} props.isDrawn Whether the changed post is shown in the theme.
 * @return {ReactElement}
 */
export default function ChangeList( { preview, isDrawn } ) {
	const {
		changes = [],
		skipped = [],
		removed = 0,
		moved = 0,
		formatting = 0,
		addresses = false,
	} = preview;
	const before = preview.post?.content ?? '';
	const after = preview.proposed ?? '';
	const blocks = useMemo(
		() => computeDiff( before, after ),
		[ before, after ]
	);
	const edited = blocks.filter( ( b ) => b.removedText || b.addedText );
	const isShortened =
		removed > 0 || edited.some( ( b ) => b.removedText && ! b.sameText );
	const count = edited.length + changes.length;

	const notes = [
		isShortened && __( 'words removed', 'plume' ),
		moved > 0 && __( 'parts moved', 'plume' ),
		formatting > 0 && __( 'formatting or settings changed', 'plume' ),
		skipped.length > 0 && __( 'not all saved', 'plume' ),
	].filter( Boolean );
	// A change to formatting alone is named by its note, not as "0 changes".
	if ( count > 0 || notes.length === 0 ) {
		notes.unshift(
			sprintf(
				/* translators: %d: number of proposed changes */
				_n( '%d change', '%d changes', count, 'plume' ),
				count
			)
		);
	}
	// The line may start with a note, which is written to follow the count.
	const summary = notes
		.join( ', ' )
		.replace( /^./u, ( first ) => first.toLocaleUpperCase() );

	return (
		<details
			className={ `plume-draft-pane__extras plume-draft-pane__changes${
				isDrawn ? '' : ' is-alone'
			}` }
			open={
				! isDrawn ||
				isShortened ||
				changes.length > 0 ||
				skipped.length > 0 ||
				moved > 0 ||
				formatting > 0 ||
				addresses
			}
		>
			<summary>{ summary }</summary>
			<PlanChanges
				heading={ __( 'Also changes', 'plume' ) }
				changes={ changes }
				skipped={ skipped }
			/>
			<ReviewLength before={ before } after={ after } />
			<InlineDiff before={ before } after={ after } changedOnly />
		</details>
	);
}
