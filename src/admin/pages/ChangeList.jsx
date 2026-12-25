import { __, sprintf } from '@wordpress/i18n';
import { isSafeHref } from '../../shared/safeHref';

/**
 * What a part of a page is called on screen.
 *
 * @param {string} type Block name without `core/`.
 * @return {string} Name, in lower case.
 */
function partName( type ) {
	return (
		{
			paragraph: __( 'paragraph', 'plume' ),
			heading: __( 'heading', 'plume' ),
			button: __( 'button', 'plume' ),
			image: __( 'picture', 'plume' ),
			cover: __( 'cover picture', 'plume' ),
			'media-text': __( 'media and text section', 'plume' ),
			'list-item': __( 'list item', 'plume' ),
			quote: __( 'quote', 'plume' ),
		}[ type ] ?? __( 'section', 'plume' )
	);
}

/**
 * The start of a section's words, enough to tell which section is meant.
 *
 * @param {string} words Words of the section.
 * @return {string} At most sixty characters of them.
 */
function opening( words = '' ) {
	return words.length > 60 ? `${ words.slice( 0, 60 ).trim() }…` : words;
}

const headings = {
	/* translators: %s: a kind of page part, for example heading. */
	text: () => __( 'New words in a %s', 'plume' ),
	/* translators: %s: a kind of page part, for example button. */
	link: () => __( 'New link on a %s', 'plume' ),
	/* translators: %s: a kind of page part, for example cover picture. */
	picture: () => __( 'New picture in a %s', 'plume' ),
	/* translators: %s: a kind of page part, for example section. */
	move: () => __( 'Move a %s', 'plume' ),
	/* translators: %s: a kind of page part, for example section. */
	remove: () => __( 'Remove a %s', 'plume' ),
};

/**
 * A picture with its description, as it is or as it will be.
 *
 * @param {Object} props
 * @param {Object} props.picture `url` and `alt`.
 * @return {ReactElement} Thumbnail and description.
 */
function Picture( { picture } ) {
	return (
		<span className="plume-page-change__picture">
			{ isSafeHref( picture?.url ) && <img src={ picture.url } alt="" /> }
			<span>
				{ picture?.alt
					? sprintf(
							/* translators: %s: the description of a picture, read out to people who cannot see it. */
							__( 'Description: %s', 'plume' ),
							picture.alt
						)
					: __( 'No description', 'plume' ) }
			</span>
		</span>
	);
}

/**
 * The old and the new value of one change, as plain text.
 *
 * @param {Object}                    props
 * @param {string|ReactElement}       props.before What is there now.
 * @param {string|ReactElement|null} props.after  What replaces it.
 * @return {ReactElement} The two values.
 */
function BeforeAfter( { before, after } ) {
	return (
		<dl className="plume-page-change__values">
			<dt>{ __( 'Now', 'plume' ) }</dt>
			<dd>{ before }</dd>
			<dt>{ __( 'New', 'plume' ) }</dt>
			<dd>{ after }</dd>
		</dl>
	);
}

/**
 * One change.
 *
 * @param {Object} props
 * @param {Object} props.change Change as the server describes it.
 * @return {ReactElement} List item.
 */
function Change( { change } ) {
	const { op, type, before, after } = change;

	return (
		<li className="plume-page-change">
			<p className="plume-page-change__heading">
				{ op === 'picture' && type === 'image'
					? __( 'New picture', 'plume' )
					: sprintf(
							( headings[ op ] ?? headings.text )(),
							partName( type )
						) }
			</p>
			{ op === 'picture' && (
				<BeforeAfter
					before={ <Picture picture={ before } /> }
					after={ <Picture picture={ after } /> }
				/>
			) }
			{ ( op === 'text' || op === 'link' ) && (
				<BeforeAfter before={ before } after={ after } />
			) }
			{ op === 'remove' && (
				<p className="plume-page-change__words">{ before }</p>
			) }
			{ op === 'move' && (
				<p className="plume-page-change__words">
					{ change.side === 'after'
						? sprintf(
								/* translators: 1: words of the section that moves, 2: words of the section it goes after. */
								__( '“%1$s” goes after “%2$s”.', 'plume' ),
								opening( before ),
								opening( change.target_words )
							)
						: sprintf(
								/* translators: 1: words of the section that moves, 2: words of the section it goes before. */
								__( '“%1$s” goes before “%2$s”.', 'plume' ),
								opening( before ),
								opening( change.target_words )
							) }
				</p>
			) }
			{ change.dropped?.length > 0 && (
				<p className="plume-page-change__warning">
					{ sprintf(
						/* translators: %s: formatting and link addresses, separated by commas. */
						__( 'The new words no longer have: %s', 'plume' ),
						change.dropped.join( ', ' )
					) }
				</p>
			) }
			{ change.caption_kept && (
				<p className="plume-page-change__warning">
					{ sprintf(
						/* translators: %s: the words under a picture. */
						__( 'The caption stays as it is: “%s”', 'plume' ),
						change.caption_kept
					) }
				</p>
			) }
		</li>
	);
}

/**
 * Every change of a proposal, in the order they were made.
 *
 * @param {Object} props
 * @param {Array}  props.changes Changes.
 * @return {ReactElement} The list.
 * @example
 * <ChangeList changes={ change.changes } />
 */
export default function ChangeList( { changes } ) {
	return (
		<ul className="plume-page-changes">
			{ changes.map( ( change, index ) => (
				<Change key={ index } change={ change } />
			) ) }
		</ul>
	);
}
