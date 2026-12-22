import { __, sprintf } from '@wordpress/i18n';

/**
 * The credits left this month. An administrator can follow it to Plan and
 * usage; for anyone else it is plain text.
 *
 * @param {Object}  props
 * @param {?Object} props.credits    `{ left, limit }`, or null when chat spends no credits.
 * @param {boolean} [props.isPaid]   Whether the site is on a paid plan.
 * @param {string}  [props.usageUrl] Plan and usage screen, or '' when the person cannot open it.
 * @param {boolean} [props.compact]  Leave out the monthly allowance, for a phone.
 * @return {ReactElement|null} The badge.
 *
 * @example
 * <CreditsBadge credits={ { left: 64, limit: 100 } } usageUrl="admin.php?page=plume-usage" />
 */
export default function CreditsBadge( {
	credits,
	isPaid = false,
	usageUrl = '',
	compact = false,
} ) {
	if ( ! credits ) {
		return null;
	}

	const text = compact
		? sprintf(
				/* translators: %d: credits left this month. */
				__( '%d credits left', 'plume' ),
				credits.left
			)
		: sprintf(
				/* translators: 1: credits left this month, 2: monthly allowance. */
				__( '%1$d of %2$d credits left', 'plume' ),
				credits.left,
				credits.limit
			);

	if ( ! usageUrl ) {
		return <span className="plume-home-badge">{ text }</span>;
	}

	// The link is a full tap target; the pill inside stays the size it looks.
	return (
		<a
			className="plume-home-badge-link"
			// The plan and its buttons are the part a free site is after.
			href={ isPaid ? usageUrl : `${ usageUrl }#plume-plan` }
		>
			<span className="plume-home-badge">{ text }</span>
		</a>
	);
}
