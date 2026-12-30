import { __, sprintf } from '@wordpress/i18n';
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
 * The prose view draws no pictures or players, so each is named where it would be.
 *
 * @param {string} html Body as it would be saved.
 * @return {string} The body with words in place of each.
 */
function nameMedia( html ) {
	// A template is inert: nothing in it loads or runs.
	const box = document.createElement( 'template' );
	box.innerHTML = html;
	for ( const el of box.content.querySelectorAll( 'img, video, audio' ) ) {
		const said = [
			el.getAttribute( 'alt' )?.trim(),
			el.getAttribute( 'src' ) ??
				el.querySelector( 'source' )?.getAttribute( 'src' ),
			el.getAttribute( 'srcset' ),
			el.getAttribute( 'poster' ),
		]
			.filter( Boolean )
			.join( ', ' );
		const stand = document.createElement( 'em' );
		stand.textContent =
			el.localName === 'img'
				? sprintf(
						/* translators: %s: a picture's description and address. */
						__( '[Picture: %s]', 'plume' ),
						said
					)
				: sprintf(
						/* translators: %s: address of a video or sound file. */
						__( '[Video or audio: %s]', 'plume' ),
						said
					);
		el.replaceWith( stand );
	}
	return box.innerHTML;
}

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
				content={
					savedContent === null ? content : nameMedia( savedContent )
				}
				isHtml={ savedContent !== null }
				className="plume-draft__content"
				allowedTags={ PROSE_TAGS }
			/>
		</>
	);
}
