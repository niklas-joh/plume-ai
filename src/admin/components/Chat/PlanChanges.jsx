import { __, isRTL, sprintf } from '@wordpress/i18n';
import { statusLabel } from '../../../shared/PostStatusBadge';
import WordChange from '../../../shared/diff/WordChange';
import './plan-changes.css';

const FIELD_NAMES = {
	status: __( 'Status', 'plume' ),
	title: __( 'Title', 'plume' ),
};

const VISIBILITY_NOTES = {
	offline: __(
		'Applying this takes the content offline. Visitors will no longer see it.',
		'plume'
	),
	unscheduled: __(
		'Applying this cancels the scheduled publication.',
		'plume'
	),
	live: __( 'Applying this makes the content public.', 'plume' ),
};

// A status that takes something away is worth a warning; going live is what was asked.
const WARNING_VISIBILITIES = [ 'offline', 'unscheduled' ];

/** One note per reason a proposed field is left out, keyed by the reason codes of the server. */
const SKIPPED_NOTES = {
	/* translators: %s: comma separated names of fields. */
	cannot_edit_field: __(
		'These fields will not change because you are not allowed to edit them: %s.',
		'plume'
	),
	/* translators: %s: comma separated names of fields. */
	site: __(
		'These fields will not change because this site does not allow it: %s.',
		'plume'
	),
};

// One-line values up to this length are set side by side; longer ones are compared word by word.
const SHORT_LENGTH = 40;

const isShort = ( text ) =>
	text.length <= SHORT_LENGTH && ! text.includes( '\n' );

/**
 * How one field changes, said once.
 *
 * @param {Object}  props
 * @param {Object}  props.change      One change from the plan preview.
 * @param {boolean} props.showCurrent Whether there is a current version to compare with.
 * @return {ReactElement|string} The new value, or the old and new values together.
 */
function ChangeValue( { change, showCurrent } ) {
	const toText = ( value ) =>
		change.field === 'status' ? statusLabel( value ) : value;
	const proposed =
		change.proposed === ''
			? __( 'Empty', 'plume' )
			: toText( change.proposed );

	if ( ! showCurrent ) {
		return proposed;
	}
	if ( change.current === '' ) {
		return (
			<>
				{ proposed }{ ' ' }
				<span className="plume-plan-changes__muted">
					{ __( 'was empty', 'plume' ) }
				</span>
			</>
		);
	}

	const current =
		change.current === null
			? __( 'Other stored data', 'plume' )
			: toText( change.current );
	let shown;
	if (
		change.field === 'status' ||
		change.current === null ||
		( isShort( change.current ) && isShort( change.proposed ) )
	) {
		shown = (
			<>
				{ /* Isolated, so right to left layout cannot swap the two around the arrow. */ }
				<bdi className="plume-plan-changes__muted">{ current }</bdi>{ ' ' }
				{ isRTL() ? '←' : '→' } <bdi>{ proposed }</bdi>
			</>
		);
	} else {
		shown = (
			<>
				<WordChange before={ current } after={ change.proposed } />
				{ change.proposed === '' && (
					<>
						{ ' ' }
						<span className="plume-plan-changes__muted">
							{ __( 'will be empty', 'plume' ) }
						</span>
					</>
				) }
			</>
		);
	}

	return (
		<>
			<div aria-hidden="true">{ shown }</div>
			<span className="screen-reader-text">
				{ sprintf(
					/* translators: 1: the old value of a field, 2: its new value. */
					__( 'Changed from %1$s to %2$s.', 'plume' ),
					current,
					proposed
				) }
			</span>
		</>
	);
}

/**
 * What applying a plan changes besides the text of the post: status, title and extra
 * fields, then the fields it proposed that will not be saved.
 *
 * Every value is rendered as text, never as markup.
 *
 * @param {Object} props
 * @param {string} props.heading Heading above the list of changes.
 * @param {Array}  props.changes Changes from the plan preview.
 * @param {Array}  props.skipped `{ key, label, reason }` of the fields that will not be saved.
 * @param {boolean} [props.showCurrent] Whether there is a current version to compare with. A new post has none.
 * @return {ReactElement|null} Nothing when there is nothing to report.
 */
export default function PlanChanges( {
	heading,
	changes,
	skipped,
	showCurrent = true,
} ) {
	if ( changes.length === 0 && skipped.length === 0 ) {
		return null;
	}

	return (
		<section className="plume-plan-changes">
			{ changes.length > 0 && (
				<>
					<h3 className="plume-plan-changes__heading">{ heading }</h3>
					<dl className="plume-plan-changes__list">
						{ changes.map( ( change ) => (
							<div
								key={ `${ change.field }:${ change.key }` }
								className="plume-plan-changes__row"
							>
								<dt className="plume-plan-changes__label">
									{ FIELD_NAMES[ change.field ] ??
										( change.label || change.key ) }
								</dt>
								<dd className="plume-plan-changes__value">
									<ChangeValue
										change={ change }
										showCurrent={ showCurrent }
									/>
								</dd>
								{ VISIBILITY_NOTES[ change.visibility ] && (
									<dd
										className={ `plume-plan-changes__note${
											WARNING_VISIBILITIES.includes(
												change.visibility
											)
												? ' plume-plan-changes__note--warning'
												: ''
										}` }
									>
										{
											VISIBILITY_NOTES[
												change.visibility
											]
										}
									</dd>
								) }
							</div>
						) ) }
					</dl>
				</>
			) }
			{ Object.entries( SKIPPED_NOTES ).map( ( [ reason, note ] ) => {
				const fields = skipped.filter(
					( field ) => field.reason === reason
				);
				return (
					fields.length > 0 && (
						<p key={ reason } className="plume-plan-changes__note">
							{ sprintf(
								note,
								fields
									.map(
										( field ) => field.label || field.key
									)
									.join( ', ' )
							) }
						</p>
					)
				);
			} ) }
		</section>
	);
}
