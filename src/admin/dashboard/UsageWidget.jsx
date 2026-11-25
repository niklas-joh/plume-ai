import { __, sprintf } from '@wordpress/i18n';
import { formatCreditsReset } from '../../shared/credits';
import { ALL_CREDITS_USED_MESSAGE } from '../../shared/constants';
import { formatProducedLine } from '../../shared/usageBreakdown';
import useUsageBreakdown from '../../shared/useUsageBreakdown';

/**
 * Compact usage widget embedded in the main Dashboard page.
 *
 * Displays a plan badge, a percentage-based quota indicator, and a progress
 * bar. Visible only when the `usage` prop is truthy (i.e. the current user
 * has the `manage_options` capability, as gated by PHP before localisation).
 *
 * @param {Object}       props
 * @param {Object|null}  props.usage  Usage summary from `NJ_Usage_Tracker::get_usage()`:
 *                                    `{ tier, tier_label, used, limit, remaining, can_use }`.
 *                                    Only `tier_label` (the plan's display name) is shown;
 *                                    the `tier` slug is never rendered.
 *                                    When null or falsy the component renders nothing.
 * @param {string}       [props.resetAt] ISO reset moment from `creditStatus.reset_at`; adds the
 *                                    "Credits reset on …" line when set and a limit applies.
 *
 * When a limit applies, the widget also fetches the site-wide breakdown itself
 * and adds the "This month on this site: …" line. `usage`
 * is localised only for `manage_options`, which the route requires, so no
 * request is made for other users.
 *
 * @return {ReactElement|null}
 *
 * @example
 * <UsageWidget usage={ data.usage ?? null } resetAt={ data.creditStatus?.reset_at } />
 */
export default function UsageWidget( { usage, resetAt = '' } ) {
	const hasLimit = usage?.limit !== null && usage?.limit !== undefined;
	// Called before the early return: hooks must run on every render.
	const { breakdown } = useUsageBreakdown( Boolean( usage ) && hasLimit );

	if ( ! usage ) {
		return null;
	}

	const { tier_label: tierLabel, used, limit, can_use: canUse } = usage;
	const producedLine = hasLimit ? formatProducedLine( breakdown ) : '';
	const usedPct = hasLimit
		? Math.min( 100, Math.round( ( used / limit ) * 100 ) )
		: 0;
	// can_use is always true since 1.11.0, so the counter decides; it never
	// exceeds the site total the Worker enforces, so it never claims this falsely.
	const exhausted = hasLimit && ( ! canUse || used >= limit );

	return (
		<div className="plume-usage-widget">
			<div className="plume-usage-widget__header">
				<span className="plume-dash-section-title">
					{ __( 'Usage', 'plume' ) }
				</span>
				{ tierLabel && (
					<span className="plume-usage-widget__plan">
						<span className="plume-usage-widget__tier-badge">
							{ tierLabel }
						</span>
					</span>
				) }
			</div>

			<div className="plume-usage-widget__value-row">
				<span
					className={ `plume-usage-widget__value${
						exhausted
							? ' plume-usage-widget__value--limit-reached'
							: ''
					}` }
				>
					{ hasLimit ? usedPct + '%' : __( 'Unlimited', 'plume' ) }
				</span>
				{ hasLimit && (
					<span className="plume-usage-widget__sub-label">
						{ __( 'of quota used', 'plume' ) }
					</span>
				) }
			</div>

			{ hasLimit && (
				<div className="plume-usage-widget__credit-count">
					{ sprintf(
						/* translators: 1: credits used, 2: monthly credit limit */
						__( '%1$s / %2$s credits', 'plume' ),
						used.toLocaleString(),
						limit.toLocaleString()
					) }
				</div>
			) }

			{ hasLimit && resetAt && (
				<div className="plume-usage-widget__reset">
					{ formatCreditsReset( resetAt ) }
				</div>
			) }

			{ producedLine && (
				<div className="plume-usage-widget__produced">
					{ producedLine }
				</div>
			) }

			{ hasLimit && (
				<div className="plume-usage-widget__bar-track">
					<div
						className={ `plume-usage-widget__bar-fill${
							exhausted
								? ' plume-usage-widget__bar-fill--limit-reached'
								: ''
						}` }
						style={ { width: `${ usedPct }%` } }
					/>
				</div>
			) }

			{ exhausted && (
				<p className="plume-usage-widget__limit-message">
					{ ALL_CREDITS_USED_MESSAGE }
				</p>
			) }
		</div>
	);
}
