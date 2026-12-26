import { useMemo } from '@wordpress/element';
import { marked } from 'marked';
import DOMPurify from 'dompurify';

marked.setOptions( { breaks: true, gfm: true } );

// What Markdown itself produces. Nothing here can load an address, so showing a
// reply never tells another server that it was read.
const MARKDOWN = {
	ALLOWED_TAGS: [
		'p',
		'br',
		'hr',
		'h1',
		'h2',
		'h3',
		'h4',
		'h5',
		'h6',
		'strong',
		'em',
		'del',
		'code',
		'pre',
		'blockquote',
		'ul',
		'ol',
		'li',
		'a',
		'table',
		'thead',
		'tbody',
		'tr',
		'th',
		'td',
	],
	ALLOWED_ATTR: [ 'href', 'title', 'align', 'start' ],
	ALLOW_DATA_ATTR: false,
	ALLOW_ARIA_ATTR: false,
};

/**
 * Sanitises HTML down to an allow-list of tags, for short model replies.
 *
 * @param {string}   html Parsed Markdown.
 * @param {string[]} tags Allowed tag names.
 * @return {string} Safe HTML.
 */
function sanitiseRestricted( html, tags ) {
	const forceRel = ( node ) => {
		if ( node.tagName === 'A' ) {
			node.setAttribute( 'rel', 'noopener noreferrer' );
		}
	};
	DOMPurify.addHook( 'afterSanitizeAttributes', forceRel );
	try {
		return DOMPurify.sanitize( html, {
			ALLOWED_TAGS: tags,
			ALLOWED_ATTR: [ 'href', 'rel' ],
			FORBID_ATTR: [ 'style', 'class', 'src', 'srcset', 'target' ],
		} );
	} finally {
		DOMPurify.removeHook( 'afterSanitizeAttributes', forceRel );
	}
}

/**
 * Renders a Markdown string as sanitised HTML.
 *
 * Parsing is memoised on `content` to avoid re-running marked + DOMPurify
 * on every parent re-render.
 *
 * @param {Object} props
 * @param {string} props.content   Raw Markdown string to render.
 * @param {string} [props.className] Optional CSS class applied to the wrapper div.
 * @param {string[]} [props.allowedTags] Restricts the output to these tags. An
 *        empty or absent list allows what Markdown produces, without images or
 *        anything else that loads an address, as in Chat. When set, links keep
 *        only `href` and get `rel="noopener noreferrer"`; `style`, `class`, `src`,
 *        `srcset` and `target` are always removed.
 * @param {boolean}  [props.isHtml] `content` is saved HTML or block markup, not Markdown.
 * @return {ReactElement}
 *
 * @example
 * <MarkdownContent content={ message.content } className="plume-bubble__markdown" />
 */
export default function MarkdownContent( {
	content,
	className,
	allowedTags,
	isHtml = false,
} ) {
	const html = useMemo( () => {
		const parsed = isHtml ? content || '' : marked.parse( content || '' );
		return allowedTags?.length
			? sanitiseRestricted( parsed, allowedTags )
			: DOMPurify.sanitize( parsed, MARKDOWN );
	}, [ content, allowedTags, isHtml ] );
	return (
		<div
			className={ className }
			dangerouslySetInnerHTML={ { __html: html } }
		/>
	);
}
