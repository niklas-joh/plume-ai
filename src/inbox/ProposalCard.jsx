import { __, sprintf } from '@wordpress/i18n';
import { dateI18n, getSettings } from '@wordpress/date';
import { Button } from '@wordpress/components';
import Badge from '../shared/Badge';

const KIND_LABELS = {
	new_post: () => __( 'New post', 'plume' ),
	edit: () => __( 'Change to a post', 'plume' ),
	other: () => __( 'Change', 'plume' ),
};

/**
 * One proposal waiting for a decision.
 *
 * The text and the time open the review panel, and so does a click anywhere else on the card that
 * is not a control. Approve and Reject are a shortcut for someone who has seen enough: a proposal that
 * has to be read first (it came from a run that read other people's text, it makes a post public, or it
 * changes a live post) offers Review instead of Approve, and cannot be ticked for bulk approval.
 *
 * @param {Object}   props
 * @param {Object}   props.item      Proposal from the inbox route.
 * @param {boolean}  props.selected  Whether it is ticked.
 * @param {boolean}  props.canSelect Whether another one may be ticked.
 * @param {boolean}  props.busy      Whether a decision is being made.
 * @param {boolean}  props.open      Whether its panel is open.
 * @param {Function} props.onSelect  Called with the id when the box changes.
 * @param {Function} props.onOpen    Called with the id.
 * @param {Function} props.onApprove Called with the id.
 * @param {Function} props.onReject  Called with the id.
 * @return {ReactElement} The card.
 */
export default function ProposalCard( {
	item,
	selected,
	canSelect,
	busy,
	open,
	onSelect,
	onOpen,
	onApprove,
	onReject,
} ) {
	const { formats } = getSettings();
	const when = item.createdAt
		? dateI18n( formats.datetime, item.createdAt )
		: '';
	const kind = ( KIND_LABELS[ item.kind ] ?? KIND_LABELS.other )();
	const selectable = item.canApply && ! item.needsSingleReview;
	const titleId = `plume-inbox-title-${ item.id }`;

	return (
		// The click is a convenience for the mouse; the button inside is the keyboard route.
		// eslint-disable-next-line jsx-a11y/click-events-have-key-events, jsx-a11y/no-noninteractive-element-interactions
		<li
			className={ `plume-inbox__card${ open ? ' is-open' : '' }` }
			onClick={ ( event ) => {
				if ( ! event.target.closest( 'button, input, a, label' ) ) {
					onOpen( item.id );
				}
			} }
		>
			<input
				type="checkbox"
				className="plume-inbox__check"
				checked={ selected }
				disabled={ ! selectable || ( ! selected && ! canSelect ) }
				onChange={ () => onSelect( item.id ) }
				aria-labelledby={ titleId }
			/>
			<div className="plume-inbox__main">
				<button
					type="button"
					id={ `plume-inbox-open-${ item.id }` }
					className="plume-inbox__open"
					aria-expanded={ open }
					onClick={ () => onOpen( item.id ) }
				>
					<span id={ titleId } className="plume-inbox__summary">
						{ item.summary }
					</span>
				</button>
				<p className="plume-inbox__meta-line">
					<Badge variant="muted">{ kind }</Badge> { item.run.skill }
					{ when && ` · ${ when }` }
				</p>
				{ item.unverifiedBase && (
					<p className="plume-inbox__note">
						{ __(
							'The post may have changed since Plume read it.',
							'plume'
						) }
					</p>
				) }
				{ ! item.canApply && item.blockedReason && (
					<p className="plume-inbox__note">{ item.blockedReason }</p>
				) }
				{ item.lastError && (
					<p className="plume-inbox__note">
						{ sprintf(
							/* translators: %s: why the last attempt to apply it failed. */
							__( 'Last attempt: %s', 'plume' ),
							item.lastError
						) }
					</p>
				) }
			</div>
			<div className="plume-inbox__actions">
				{ item.canApply && ! item.needsSingleReview ? (
					<Button
						variant="primary"
						size="small"
						disabled={ busy }
						accessibleWhenDisabled
						onClick={ () => onApprove( item.id ) }
					>
						{ __( 'Approve', 'plume' ) }
					</Button>
				) : (
					<Button
						variant="secondary"
						size="small"
						onClick={ () => onOpen( item.id ) }
					>
						{ __( 'Review', 'plume' ) }
					</Button>
				) }
				<Button
					variant="tertiary"
					size="small"
					isDestructive
					disabled={ busy }
					accessibleWhenDisabled
					onClick={ () => onReject( item.id ) }
				>
					{ __( 'Reject', 'plume' ) }
				</Button>
			</div>
		</li>
	);
}
