import { CircleSlash } from 'lucide-react';
import { __ } from '@wordpress/i18n';
import CreditActions from './CreditActions';
import { formatCreditsReset, getCreditStatus } from './credits';
import { formatProducedLine } from './usageBreakdown';
import useUsageBreakdown from './useUsageBreakdown';
import './out-of-credits.css';

/**
 * Banner shown when a Worker request fails with a credit-exhaustion error.
 *
 * Says "Get more credits" rather than "Upgrade to Pro" because BYOK sites
 * structurally never reach this state (they call their own API key
 * directly, bypassing the Worker's credit ledger entirely) — both Free and
 * Pro Managed tiers have a real monthly ceiling and can land here, so the
 * copy and CTA must make sense for an already-paying Pro Managed user too,
 * not just imply "upgrade from Free."
 *
 * Credits follow the UTC calendar month, not a subscription's billing cycle,
 * so the copy says "this month" and names the day they reset.
 *
 * Both ways forward come from CreditActions: the own-key link for users who
 * can open Settings (`settingsUrl` is empty without `manage_options`, and those
 * users are asked to contact their administrator instead), and the pricing link.
 *
 * It also says what this month produced on the site
 * ("This month on this site: 12 drafts, …"), fetched once per page load. The
 * route needs `manage_options`, so the fetch runs only when `settingsUrl` is
 * non-empty (PHP leaves it empty without that capability); other users see
 * the notice without the line and cause no request.
 *
 * The pricing link carries UTM tags naming the screen, and a click records an
 * opt-in `upgrade_click` event (queued by the server only with consent).
 *
 * @param {Object}    props
 * @param {string}    props.websiteUrl    Base marketing-site URL (no trailing slash) used to build the pricing link.
 * @param {string}    props.screen        Screen showing the notice: `'chat'`, `'editor'`, `'images'` or `'seo'`.
 * @param {string}    [props.settingsUrl] Plume settings URL; when non-empty, adds the "use your own API key" link.
 * @param {string}    [props.resetAt]     ISO reset moment; defaults to the localised `plumeData.creditStatus.reset_at`.
 * @param {boolean}   [props.pictures]    True when the credits were for pictures: the way out is another picture AI.
 * @param {ReactNode} [props.children]    Extra content shown after the message.
 * @return {ReactElement}
 *
 * @example
 * <OutOfCreditsNotice
 *     websiteUrl="https://wpaimind.com"
 *     screen="chat"
 *     settingsUrl={ window.plumeData?.settingsUrl }
 * />
 */
export default function OutOfCreditsNotice( {
	websiteUrl,
	screen,
	settingsUrl = '',
	resetAt = getCreditStatus()?.reset_at ?? '',
	pictures = false,
	children = null,
} ) {
	const resetSentence = formatCreditsReset( resetAt );
	const { breakdown } = useUsageBreakdown( Boolean( settingsUrl ) );
	const producedLine = formatProducedLine( breakdown );

	return (
		<div className="plume-out-of-credits-banner">
			<CircleSlash size={ 18 } aria-hidden="true" />
			<span className="plume-out-of-credits-banner__text">
				{ __( 'You’ve used all of this month’s credits.', 'plume' ) }
				{ resetSentence && ` ${ resetSentence }` }
				{ producedLine && ` ${ producedLine }` }
				{ children }
			</span>
			<CreditActions
				websiteUrl={ websiteUrl }
				screen={ screen }
				settingsUrl={ settingsUrl }
				placement="out_of_credits"
				pictures={ pictures }
			/>
		</div>
	);
}
