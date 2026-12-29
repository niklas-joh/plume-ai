import { __, sprintf } from '@wordpress/i18n';
import './change-list.css';

// An escaped character, a link, or a bold, italic or code mark.
const MARKS = /\\([\\`*[\]])|\[((?:\\.|[^\\[\]])*)\]\([^)]*\)|[*`]/g;

/**
 * Words with their bold, italic, code and link marks taken off.
 *
 * @param {string} words Words as the server describes them.
 * @return {string}
 */
function plain( words ) {
	return String( words ?? '' ).replace(
		MARKS,
		( mark, literal, linked ) => literal ?? plain( linked )
	);
}

/**
 * Enough of a section's words to tell which one is meant: its first line, which
 * is its heading where it has one.
 *
 * @param {string} words The section's words.
 * @return {string}
 */
function start( words ) {
	const [ first ] = String( words ?? '' ).split( '\n' );
	return first.length > 40 ? `${ first.slice( 0, 40 ).trim() }…` : first;
}

/**
 * One side of a change, as plain text.
 *
 * @param {string}              op    Kind of change.
 * @param {string|Array|Object} value Before or after, as that kind has it.
 * @return {string}
 */
function show( op, value ) {
	if ( 'table' === op ) {
		return value
			.map( ( row ) => row.map( plain ).join( ', ' ) )
			.join( '; ' );
	}
	if ( 'picture' === op ) {
		return value.alt || __( 'A picture with no description', 'plume' );
	}
	return 'link' === op ? value : plain( value );
}

/**
 * Words of several lines start under their label, not beside it.
 *
 * @param {string} words One side of a change.
 * @return {string}
 */
function under( words ) {
	return words.includes( '\n' ) ? `\n${ words }` : words;
}

/**
 * What a moved or removed section was, or will be, in a sentence.
 *
 * @param {Object}  change   One entry of the server's `changes`.
 * @param {boolean} proposed Whether the change is still to be made.
 * @return {string}
 */
function rearranged( change, proposed ) {
	const what = start( change.before );
	if ( 'remove' === change.op ) {
		if ( proposed ) {
			/* translators: %s: the first words of a section. */
			return sprintf( __( 'Remove the section “%s”', 'plume' ), what );
		}
		/* translators: %s: the first words of a section. */
		return sprintf( __( 'Removed the section “%s”', 'plume' ), what );
	}
	const target = start( change.target_words );
	if ( 'before' === change.side ) {
		if ( proposed ) {
			/* translators: 1 and 2: the first words of two sections. */
			const move = __( 'Move “%1$s” above “%2$s”', 'plume' );
			return sprintf( move, what, target );
		}
		/* translators: 1 and 2: the first words of two sections. */
		const moved = __( 'Moved “%1$s” above “%2$s”', 'plume' );
		return sprintf( moved, what, target );
	}
	if ( proposed ) {
		/* translators: 1 and 2: the first words of two sections. */
		const move = __( 'Move “%1$s” below “%2$s”', 'plume' );
		return sprintf( move, what, target );
	}
	/* translators: 1 and 2: the first words of two sections. */
	const moved = __( 'Moved “%1$s” below “%2$s”', 'plume' );
	return sprintf( moved, what, target );
}

/**
 * What kind of change it is, in a few words.
 *
 * @param {Object} change One entry of the server's `changes`.
 * @return {string}
 */
function label( change ) {
	if ( 'add_text' === change.op ) {
		const target = start( change.target_words );
		// An empty post has nothing to name.
		if ( ! target ) {
			return __( 'New writing', 'plume' );
		}
		if ( 'before' === change.side ) {
			/* translators: %s: the first words of a part. */
			return sprintf( __( 'New writing above “%s”', 'plume' ), target );
		}
		/* translators: %s: the first words of a part. */
		return sprintf( __( 'New writing below “%s”', 'plume' ), target );
	}
	if ( 'add_section' === change.op ) {
		const target = start( change.target_words );
		if ( 'before' === change.side ) {
			/* translators: %s: the first words of a section. */
			return sprintf( __( 'New section above “%s”', 'plume' ), target );
		}
		/* translators: %s: the first words of a section. */
		return sprintf( __( 'New section below “%s”', 'plume' ), target );
	}
	return {
		text: __( 'Words', 'plume' ),
		link: __( 'Link', 'plume' ),
		picture: __( 'Picture', 'plume' ),
		table: __( 'Table rows', 'plume' ),
		swap_section: __( 'Swapped section', 'plume' ),
	}[ change.op ];
}

/**
 * What the page says, or will say, after a change.
 *
 * @param {Object}  change   One entry of the server's `changes`.
 * @param {boolean} proposed Whether the change is still to be made.
 * @return {string}
 */
function outcome( change, proposed ) {
	const words = under( show( change.op, change.after ) );
	if ( proposed ) {
		/* translators: %s: what the page will say. */
		return sprintf( __( 'After: %s', 'plume' ), words );
	}
	/* translators: %s: what the page says now. */
	return sprintf( __( 'Now: %s', 'plume' ), words );
}

/**
 * What one change does, in a sentence or a before and after.
 *
 * @param {Object}  props
 * @param {Object}  props.change   One entry of the server's `changes`.
 * @param {boolean} props.proposed Whether the change is still to be made.
 * @return {ReactElement}
 */
function Change( { change, proposed } ) {
	const { op, before, gone = [] } = change;

	if ( 'move' === op || 'remove' === op ) {
		return <li>{ rearranged( change, proposed ) }</li>;
	}

	return (
		<li>
			<strong>{ label( change ) }</strong>
			{ 'add_section' !== op && 'add_text' !== op && (
				<span className="plume-change-list__before">
					{ sprintf(
						/* translators: %s: what the page said before. */
						__( 'Before: %s', 'plume' ),
						under( show( op, before ) )
					) }
				</span>
			) }
			<span>{ outcome( change, proposed ) }</span>
			{ gone.length > 0 && (
				<span className="plume-change-list__warning">
					{ sprintf(
						/* translators: %s: figures or email addresses, separated by commas. */
						__( 'Left out: %s', 'plume' ),
						gone.join( ', ' )
					) }
				</span>
			) }
		</li>
	);
}

/**
 * Each change to a page, then every address that came or went.
 *
 * @example
 * <ChangeList changes={ result.changes } addresses={ result.addresses } />
 *
 * @param {Object}  props
 * @param {Array}   props.changes    What each change does.
 * @param {Object}  props.addresses  `{added, removed}`.
 * @param {boolean} [props.proposed] Whether the changes are still to be made.
 * @return {ReactElement}
 */
export default function ChangeList( { changes, addresses, proposed = false } ) {
	return (
		<>
			{ changes.length > 0 && (
				<>
					<h3>
						{ proposed
							? __( 'What will change', 'plume' )
							: __( 'What changed', 'plume' ) }
					</h3>
					<ul className="plume-change-list">
						{ changes.map( ( change, i ) => (
							<Change
								key={ i }
								change={ change }
								proposed={ proposed }
							/>
						) ) }
					</ul>
				</>
			) }
			{ addresses.added.length + addresses.removed.length > 0 && (
				<>
					<h3>{ __( 'Check these addresses', 'plume' ) }</h3>
					<ul className="plume-change-list">
						{ addresses.added.map( ( url ) => (
							<li key={ `added-${ url }` }>
								<strong>{ __( 'New', 'plume' ) }</strong>
								<span>{ url }</span>
							</li>
						) ) }
						{ addresses.removed.map( ( url ) => (
							<li key={ `removed-${ url }` }>
								<strong>
									{ __( 'No longer used there', 'plume' ) }
								</strong>
								<span>{ url }</span>
							</li>
						) ) }
					</ul>
				</>
			) }
		</>
	);
}
