import MarkdownContent from '../../../shared/MarkdownContent';

// Prose only: no images or styles, which could load from elsewhere or hide part
// of what is being approved.
const PROSE_TAGS = [
	'h1',
	'h2',
	'h3',
	'h4',
	'h5',
	'h6',
	'p',
	'br',
	'hr',
	'ul',
	'ol',
	'li',
	'strong',
	'em',
	'del',
	'a',
	'blockquote',
	'code',
	'pre',
	'table',
	'thead',
	'tbody',
	'tr',
	'th',
	'td',
];

/**
 * A new post's title and body as plain writing, in Plume's own style.
 *
 * @param {Object}  props
 * @param {string}  props.title          Title.
 * @param {string}  [props.outline]      Short summary, shown under the title.
 * @param {string}  props.content        Body as the assistant wrote it (Markdown).
 * @param {?string} [props.savedContent] The body as it would be saved, read in place of `content`.
 * @return {ReactElement}
 *
 * @example
 * <DraftText title="Caring for linen" content={ plan.content } />
 */
export default function DraftText( {
	title,
	outline = '',
	content,
	savedContent = null,
} ) {
	return (
		<>
			<h2 className="plume-draft__title">{ title }</h2>
			{ outline && <p className="plume-draft__outline">{ outline }</p> }
			<MarkdownContent
				content={ savedContent ?? content }
				isHtml={ savedContent !== null }
				className="plume-draft__content"
				allowedTags={ PROSE_TAGS }
			/>
		</>
	);
}
