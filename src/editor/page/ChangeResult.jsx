import { __, sprintf } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';

/**
 * Words with their bold, italic, code and link marks taken off.
 *
 * @param {string} words Words as the server describes them.
 * @return {string}
 */
function plain( words ) {
	return String( words ?? '' )
		.replace( /\[([^\]]*)\]\([^)]*\)/g, '$1' )
		.replace( /\*\*|\*|`/g, '' );
}

/**
 * Enough of a section's words to tell which one is meant.
 *
 * @param {string} words The section's words.
 * @return {string}
 */
function start( words ) {
	const all = String( words ?? '' );
	return all.length > 40 ? `${ all.slice( 0, 40 ).trim() }…` : all;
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
 * What one change did, in a sentence or a before and after.
 *
 * @param {Object} props
 * @param {Object} props.change One entry of the server's `changes`.
 * @return {ReactElement}
 */
function Change( { change } ) {
	const { op, before, after } = change;

	if ( 'move' === op || 'remove' === op ) {
		let what;
		if ( 'remove' === op ) {
			what = sprintf(
				/* translators: %s: the first words of a section. */
				__( 'Removed the section “%s”', 'plume' ),
				start( before )
			);
		} else if ( 'before' === change.side ) {
			what = sprintf(
				/* translators: 1 and 2: the first words of two sections. */
				__( 'Moved “%1$s” above “%2$s”', 'plume' ),
				start( before ),
				start( change.target_words )
			);
		} else {
			what = sprintf(
				/* translators: 1 and 2: the first words of two sections. */
				__( 'Moved “%1$s” below “%2$s”', 'plume' ),
				start( before ),
				start( change.target_words )
			);
		}
		return <li>{ what }</li>;
	}

	const names = {
		text: __( 'Words', 'plume' ),
		link: __( 'Link', 'plume' ),
		picture: __( 'Picture', 'plume' ),
		table: __( 'Table rows', 'plume' ),
	};

	return (
		<li>
			<strong>{ names[ op ] }</strong>
			<span className="plume-page-change__before">
				{ sprintf(
					/* translators: %s: what the page said before. */
					__( 'Before: %s', 'plume' ),
					show( op, before )
				) }
			</span>
			<span>
				{ sprintf(
					/* translators: %s: what the page says now. */
					__( 'Now: %s', 'plume' ),
					show( op, after )
				) }
			</span>
		</li>
	);
}

/**
 * The answer to the last request: what was said, what changed, every address
 * that came or went, the way to undo it and what it cost.
 *
 * @example
 * <ChangeResult result={ state.result } />
 *
 * @param {Object}      props
 * @param {Object}      props.result
 * @param {string}      props.result.answer    What the model said.
 * @param {Array}       props.result.changes   What each change did.
 * @param {Object}      props.result.addresses `{added, removed}`.
 * @param {number}      props.result.credits   Credits used.
 * @param {string|null} props.result.after     The page as the change left it.
 * @return {ReactElement}
 */
export default function ChangeResult( { result } ) {
	const { answer, changes, addresses, credits, after } = result;
	const content = useSelect(
		( select ) => select( 'core/editor' ).getEditedPostContent(),
		[]
	);
	const isUnsaved = useSelect(
		( select ) => select( 'core/editor' ).isEditedPostDirty(),
		[]
	);
	const { undo } = useDispatch( 'core/editor' );

	return (
		<div className="plume-page-change__result">
			{ answer && <p role="status">{ answer }</p> }
			{ changes.length > 0 && (
				<>
					<h3>{ __( 'What changed', 'plume' ) }</h3>
					<ul className="plume-page-check__list">
						{ changes.map( ( change, i ) => (
							<Change key={ i } change={ change } />
						) ) }
					</ul>
				</>
			) }
			{ addresses.added.length + addresses.removed.length > 0 && (
				<>
					<h3>{ __( 'Check these addresses', 'plume' ) }</h3>
					<ul className="plume-page-check__list">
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
			{ null !== after && (
				<>
					{ isUnsaved && (
						<p>
							{ __(
								'Nothing is live until you press Save.',
								'plume'
							) }
						</p>
					) }
					<Button
						__next40pxDefaultSize
						variant="secondary"
						onClick={ () => undo() }
						// Undo would take back whatever was done since, not this change.
						disabled={ content !== after }
						accessibleWhenDisabled
					>
						{ __( 'Undo', 'plume' ) }
					</Button>
				</>
			) }
			<p className="plume-page-change__credits">
				{ sprintf(
					/* translators: %d: number of credits. */
					__( 'Credits used: %d', 'plume' ),
					credits
				) }
			</p>
		</div>
	);
}
