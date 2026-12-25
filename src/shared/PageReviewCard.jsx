import { Button } from '@wordpress/components';
import { useId } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { pageReviewUrl } from './pageReviewUrl';

/**
 * A waiting change to a designed page: it is read and approved on its own screen.
 *
 * @param {Object}   props
 * @param {Object}   props.plan            Waiting change: `id`, `post_id`, `title`, `change_count`.
 * @param {Function} props.onDismiss       Drops the change.
 * @param {?string}  [props.blockedReason] Why the screen cannot be opened yet.
 * @return {ReactElement} The card.
 * @example
 * <PageReviewCard plan={ plan } onDismiss={ dismiss } />
 */
export default function PageReviewCard( { plan, onDismiss, blockedReason } ) {
	const noteId = useId();
	const count = Number( plan.change_count ) || 0;
	const link = blockedReason
		? {
				disabled: true,
				accessibleWhenDisabled: true,
				'aria-describedby': noteId,
			}
		: { href: pageReviewUrl( plan.post_id, plan.id ) };

	return (
		<div className="plume-plan-card">
			<div className="plume-plan-card__body">
				<p className="plume-plan-card__title">
					{ sprintf(
						/* translators: %s: title of a page. */
						__( 'Changes to “%s” are ready to review', 'plume' ),
						plan.title
					) }
				</p>
				<p className="plume-plan-card__outline">
					{ sprintf(
						/* translators: %d: how many changes. */
						_n(
							'%d change. Nothing is saved until you approve it.',
							'%d changes. Nothing is saved until you approve them.',
							count,
							'plume'
						),
						count
					) }
				</p>
				{ blockedReason && (
					<p id={ noteId } className="plume-plan-card__note">
						{ blockedReason }
					</p>
				) }
			</div>
			<div className="plume-plan-card__actions">
				<Button variant="primary" { ...link }>
					{ __( 'Review and approve', 'plume' ) }
				</Button>
				<Button variant="tertiary" onClick={ onDismiss }>
					{ __( 'Dismiss', 'plume' ) }
				</Button>
			</div>
		</div>
	);
}
