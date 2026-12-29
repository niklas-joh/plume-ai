import { useEffect, useRef } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import { otherPostNote, useChatHost } from './ChatHost';

const BLOCKED_ID = 'plume-plan-blocked';

/**
 * A new or changed post that waits beside the editor until the person asks to
 * see it, so it never covers what they are writing.
 *
 * Stays mounted without a plan, so a card that arrives is announced.
 *
 * @param {Object}   props
 * @param {?Object}  props.plan          Waiting plan, or null.
 * @param {boolean}  props.isReviewing   Whether the review is open.
 * @param {boolean}  props.isBusy        A reply is on its way, and may bring a newer plan.
 * @param {?string}  props.blockedReason Why the plan cannot be applied yet.
 * @param {Function} props.onReview      Opens the review.
 * @param {Function} props.onLeave       Takes the focus once the card is gone.
 * @return {ReactElement} The card.
 *
 * @example
 * <PlanReadyCard plan={ plan } isReviewing={ false } isBusy={ false } blockedReason={ null } onReview={ open } onLeave={ focusBox } />
 */
export default function PlanReadyCard( {
	plan,
	isReviewing,
	isBusy,
	blockedReason,
	onReview,
	onLeave,
} ) {
	const host = useChatHost();
	const reviewRef = useRef( null );
	const wasReviewingRef = useRef( false );
	let title = '';
	if ( plan ) {
		title =
			plan.plan_type === 'update'
				? __( 'An update is ready to review', 'plume' )
				: __( 'A new post is ready to review', 'plume' );
	}
	const note = otherPostNote( host, plan );

	// Back to the Review button, or to the message box once the card is gone.
	useEffect( () => {
		if ( wasReviewingRef.current && ! isReviewing ) {
			const button = reviewRef.current;
			if ( button && ! button.disabled ) {
				button.focus();
			} else {
				onLeave();
			}
		}
		wasReviewingRef.current = isReviewing;
		// Only the review closing moves the focus.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ isReviewing ] );

	return (
		<>
			<p className="screen-reader-text" role="status">
				{ title }
			</p>
			{ plan && (
				<div className="plume-plan-card">
					<div className="plume-plan-card__body">
						<p className="plume-plan-card__title">{ title }</p>
						{ note && (
							<p className="plume-plan-card__note">{ note }</p>
						) }
						{ blockedReason && (
							<p
								id={ BLOCKED_ID }
								className="plume-plan-card__note"
							>
								{ blockedReason }
							</p>
						) }
					</div>
					<div className="plume-plan-card__actions">
						<Button
							ref={ reviewRef }
							variant="primary"
							onClick={ onReview }
							disabled={ isBusy || !! blockedReason }
							aria-describedby={
								blockedReason ? BLOCKED_ID : undefined
							}
						>
							{ __( 'Review', 'plume' ) }
						</Button>
					</div>
				</div>
			) }
		</>
	);
}
