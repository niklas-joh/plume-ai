import { lcsTokens } from './computeDiff';

// Below this share of common words the two values are unrelated, so marking
// single words would be noise. The same figure the post text comparison uses.
const MIN_SHARED = 0.4;

// The comparison holds a table of old words times new words.
const MAX_COMPARISONS = 250000;

const toWords = ( text ) => text.split( /\s+/ ).filter( Boolean );

/**
 * The runs of words that stayed, went and arrived.
 *
 * @param {string} before Old text.
 * @param {string} after  New text.
 * @return {Array<{type: string, text: string}>|null} Null when both texts are better shown in full.
 */
function wordRuns( before, after ) {
	const oldWords = toWords( before );
	const newWords = toWords( after );
	// Marking single words joins them with spaces, which would hide line breaks.
	if (
		/[\r\n]/.test( before + after ) ||
		oldWords.join( ' ' ) === newWords.join( ' ' ) ||
		oldWords.length * newWords.length > MAX_COMPARISONS
	) {
		return null;
	}

	const runs = [];
	let removed = [];
	let added = [];
	let kept = [];
	let shared = 0;
	let oldIndex = 0;
	let newIndex = 0;
	const add = ( type, words ) => {
		if ( words.length > 0 ) {
			runs.push( { type, text: words.join( ' ' ) } );
		}
	};
	const flushChanged = () => {
		add( 'remove', removed );
		add( 'add', added );
		removed = [];
		added = [];
	};
	const flushKept = () => {
		add( 'equal', kept );
		kept = [];
	};

	lcsTokens( oldWords, newWords ).forEach( ( { type } ) => {
		const oldWord = type === 'add' ? null : oldWords[ oldIndex++ ];
		const newWord = type === 'remove' ? null : newWords[ newIndex++ ];
		// The comparison ignores case, but a change of case is still a change.
		if ( oldWord === newWord ) {
			flushChanged();
			kept.push( newWord );
			shared++;
			return;
		}
		flushKept();
		if ( oldWord !== null ) {
			removed.push( oldWord );
		}
		if ( newWord !== null ) {
			added.push( newWord );
		}
	} );
	flushChanged();
	flushKept();

	return ( 2 * shared ) / ( oldWords.length + newWords.length ) < MIN_SHARED
		? null
		: runs;
}

const MARKS = {
	remove: { Tag: 'del', className: 'plume-diff-del' },
	add: { Tag: 'ins', className: 'plume-diff-ins' },
};

/**
 * One text showing how a value changes: words that go are struck through and words
 * that arrive are marked. Values with little in common are shown one after the other.
 *
 * Both values are plain text and are never read as markup or Markdown.
 *
 * @param {Object} props
 * @param {string} props.before Old text.
 * @param {string} props.after  New text. Empty shows the old text struck through.
 * @return {ReactElement} The marked text.
 *
 * @example
 * <WordChange before="We sell blue widgets" after="We sell green widgets" />
 */
export default function WordChange( { before, after } ) {
	const runs = wordRuns( before, after ) ?? [
		{ type: 'remove', text: before },
		{ type: 'add', text: after },
	];

	return (
		<div className="plume-diff-block__inline" dir="auto">
			{ runs
				.filter( ( run ) => run.text !== '' )
				.map( ( { type, text }, index ) => {
					const { Tag, className } = MARKS[ type ] ?? {
						Tag: 'span',
					};
					return (
						// The runs never reorder, so their place identifies them.
						<span key={ index }>
							{ index > 0 && ' ' }
							<Tag className={ className }>{ text }</Tag>
						</span>
					);
				} ) }
		</div>
	);
}
