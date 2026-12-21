import MarkdownContent from '../../../shared/MarkdownContent';
import { splitStreamingText } from './streamingText';

/**
 * The reply while it is being written.
 *
 * Marked `aria-busy` and deliberately not a live region: reading out every
 * fragment is noise. MessageList's status region says what is happening, and
 * the finished message replaces this bubble once the turn is done. The text
 * is a draft only; it never becomes a message.
 *
 * Finished paragraphs render as Markdown and the paragraph still arriving as
 * plain text, so the reply is parsed once per paragraph rather than on every
 * update (see splitStreamingText()).
 *
 * @param {Object} props
 * @param {string} props.text Markdown received so far.
 * @return {ReactElement} The bubble.
 */
export default function StreamingBubble( { text } ) {
	const { settled, tail } = splitStreamingText( text );
	return (
		<div
			className="plume-bubble plume-bubble--ai plume-bubble--streaming"
			aria-busy="true"
		>
			<div className="plume-bubble__content">
				{ settled !== '' && (
					<MarkdownContent
						content={ settled }
						className="plume-bubble__markdown"
					/>
				) }
				{ tail !== '' && (
					<p className="plume-bubble__tail">{ tail }</p>
				) }
			</div>
		</div>
	);
}
