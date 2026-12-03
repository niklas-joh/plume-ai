import MarkdownContent from '../../../shared/MarkdownContent';

/**
 * The reply while it is being written.
 *
 * Marked `aria-busy` and deliberately not a live region: reading out every
 * fragment is noise. MessageList's status region says what is happening, and
 * the finished message replaces this bubble once the turn is done. The text
 * is a draft only; it never becomes a message.
 *
 * @param {Object} props
 * @param {string} props.text Markdown received so far.
 * @return {ReactElement} The bubble.
 */
export default function StreamingBubble( { text } ) {
	return (
		<div
			className="plume-bubble plume-bubble--ai plume-bubble--streaming"
			aria-busy="true"
		>
			<div className="plume-bubble__content">
				<MarkdownContent
					content={ text }
					className="plume-bubble__markdown"
				/>
			</div>
		</div>
	);
}
