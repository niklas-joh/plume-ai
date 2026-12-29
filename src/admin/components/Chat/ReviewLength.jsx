import { __, _n, sprintf } from '@wordpress/i18n';
import { count } from '@wordpress/wordcount';

/**
 * A length in the unit of the site language, such as "512 words".
 *
 * @param {string} content Post content as stored.
 * @param {string} type    'words', or one of the two character types of WordPress.
 * @return {string} The length with its unit.
 */
function amountText( content, type ) {
	// The server's lines naming blocks the review cannot show are not part of the post.
	// Class name emitted by UnseenBlocks::line() in includes/Tools/UnseenBlocks.php — keep in sync.
	const amount = count(
		content.replace( /<p class="plume-unseen">[^<]*<\/p>/g, '' ),
		type
	);
	const format =
		type === 'words'
			? /* translators: %s: number of words. */
				_n( '%s word', '%s words', amount, 'plume' )
			: /* translators: %s: number of characters. */
				_n( '%s character', '%s characters', amount, 'plume' );

	return sprintf( format, amount.toLocaleString() );
}

/**
 * How long a post is now and how long an update would leave it, so that a rewrite which
 * lost much of the text is plain before it is applied.
 *
 * Counted as the block editor counts it: some languages count characters, not words.
 *
 * @param {Object} props
 * @param {string} props.before Current content of the post.
 * @param {string} props.after  Content as it would be saved.
 * @return {ReactElement}
 */
export default function ReviewLength( { before, after } ) {
	const type = window.plumeData?.wordCountType ?? 'words';
	const text = sprintf(
		/* translators: 1: length of the post now, such as "512 words", 2: its length after the change. */
		__( 'Length: %1$s now, %2$s after this change.', 'plume' ),
		amountText( before, type ),
		amountText( after, type )
	);

	return <p className="plume-review-drawer__length">{ text }</p>;
}
