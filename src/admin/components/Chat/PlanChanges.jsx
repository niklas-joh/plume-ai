import { __, sprintf } from '@wordpress/i18n';
import { statusLabel } from '../../../shared/PostStatusBadge';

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

/**
 * The stored value of a change, in words where there is no text to show.
 *
 * @param {Object} change One change from the plan preview.
 * @return {string} Text to show.
 */
function currentText( change ) {
	if ( change.current === null ) {
		return __( 'Other stored data', 'plume' );
	}
	if ( change.current === '' ) {
		return __( 'Not set', 'plume' );
	}
	return change.field === 'status'
		? statusLabel( change.current )
		: change.current;
}

/**
 * The proposed value of a change.
 *
 * @param {Object} change One change from the plan preview.
 * @return {string} Text to show.
 */
function proposedText( change ) {
	if ( change.proposed === '' ) {
		return __( 'Empty', 'plume' );
	}
	return change.field === 'status'
		? statusLabel( change.proposed )
		: change.proposed;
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
								{ showCurrent && (
									<dd className="plume-plan-changes__current">
										<span>
											{ __( 'Current', 'plume' ) }
										</span>{ ' ' }
										{ currentText( change ) }
									</dd>
								) }
								<dd className="plume-plan-changes__new">
									<span>{ __( 'New', 'plume' ) }</span>{ ' ' }
									{ proposedText( change ) }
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
