import { useMemo } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { computeDiff } from './computeDiff';
import DiffNotes from './DiffNotes';
import { toDiffRows, ROW_KINDS } from './diffRows';
import { htmlToText } from './htmlToText';
import './inline-diff.css';

/**
 * Read-only before/after view of a proposed text change, with no comments.
 *
 * A light sibling of the review drawer's DiffView for small surfaces such as
 * a block-toolbar popover. Word-level edits are shown inline with
 * `<del>`/`<ins>` markers; most screen readers do not announce those, so each
 * changed row also carries a hidden plain "Before … After …" text and the
 * visual diff is hidden from assistive technology. A change to links, images or
 * formatting is named in plain lines under its row.
 *
 * @param {Object}  props
 * @param {boolean} [props.changedOnly] Leave out the paragraphs that stay as they are.
 * @param {string}  props.before Current content (block markup or HTML).
 * @param {string} props.after  Proposed content (Markdown or HTML). Treated as
 *                              Markdown; raw HTML passthrough also works.
 * @return {Element} The diff.
 * @example
 * <InlineDiff before={ block.attributes.content } after={ suggestion } />
 */
export default function InlineDiff( { before, after, changedOnly = false } ) {
	const rows = useMemo( () => {
		const all = toDiffRows( computeDiff( before ?? '', after ?? '' ) );
		return changedOnly
			? all.filter( ( row ) => row.kind !== ROW_KINDS.UNCHANGED )
			: all;
	}, [ before, after, changedOnly ] );

	return (
		<div
			className="plume-inline-diff"
			role="group"
			aria-label={ __( 'Proposed change', 'plume' ) }
		>
			{ rows.map( ( row ) => {
				// ROW_KINDS.INLINE rows render with --changed, not --inline; the name
				// reflects the data model (word-level diff), not the CSS state.
				if ( row.kind === ROW_KINDS.INLINE ) {
					return (
						<div
							key={ row.id }
							className="plume-inline-diff__row plume-inline-diff__row--changed"
						>
							<span className="screen-reader-text">
								{ sprintf(
									/* translators: 1: current text, 2: proposed text. */
									__( 'Before: %1$s After: %2$s', 'plume' ),
									htmlToText( row.before ?? '' ),
									htmlToText( row.after ?? '' )
								) }
							</span>
							{ /* Sanitised with DOMPurify in computeDiff(). */ }
							<div
								aria-hidden="true"
								dangerouslySetInnerHTML={ { __html: row.html } }
							/>
							<DiffNotes details={ row.details } />
						</div>
					);
				}

				const srLabel = {
					[ ROW_KINDS.REMOVED ]: __( 'Removed:', 'plume' ),
					[ ROW_KINDS.ADDED ]: __( 'Added:', 'plume' ),
					[ ROW_KINDS.MARKUP ]: __( 'Changed:', 'plume' ),
				}[ row.kind ];
				// --markup is not a CSS modifier class; map it to --changed, which shares its visual treatment.
				const modifier =
					row.kind === ROW_KINDS.MARKUP ? 'changed' : row.kind;

				return (
					<div
						key={ row.id }
						className={ `plume-inline-diff__row plume-inline-diff__row--${ modifier }` }
					>
						{ srLabel && (
							<span className="screen-reader-text">
								{ srLabel }
							</span>
						) }
						{ /* Sanitised with DOMPurify in computeDiff(). */ }
						<div dangerouslySetInnerHTML={ { __html: row.html } } />
						<DiffNotes details={ row.details } />
					</div>
				);
			} ) }
		</div>
	);
}
