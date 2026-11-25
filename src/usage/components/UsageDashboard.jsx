import { useState, useEffect } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { BarChart2, Zap, Loader2 } from 'lucide-react';
import apiFetch from '@wordpress/api-fetch';
import { getErrorMessage } from '../../shared/errors';
import CreditActions from '../../shared/CreditActions';
import { formatCreditsReset } from '../../shared/credits';
import {
	ALL_CREDITS_USED_MESSAGE,
	DEFAULT_WEBSITE_URL,
} from '../../shared/constants';
import PageHeader from '../../shared/PageHeader';
import Screen from '../../shared/Screen';
import { formatProducedLine } from '../../shared/usageBreakdown';
import UsageBreakdown from './UsageBreakdown';

// Sites on their own API key have no managed credits, so no breakdown.
// Compared only, never rendered.
const BYOK_TIER = 'pro_byok';

/**
 * Admin page showing monthly credit usage stats fetched from the REST API.
 *
 * Displays used, remaining, and monthly limit counts with a proportional
 * progress bar. When no limit applies (unlimited tier), the bar is hidden
 * and remaining shows ∞. The bar turns red when the limit is exhausted.
 * The quota card shows the reset date and, when credits are low or used up,
 * the ways forward. Below it, the site-wide breakdown by feature.
 *
 * @return {ReactElement}
 */
export default function UsageDashboard() {
	const [ data, setData ] = useState( null );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ error, setError ] = useState( null );

	useEffect( () => {
		apiFetch( { path: '/plume/v1/usage' } )
			.then( setData )
			.catch( ( e ) =>
				setError(
					getErrorMessage(
						e,
						__( 'Failed to load usage data.', 'plume' )
					)
				)
			)
			.finally( () => setIsLoading( false ) );
	}, [] );

	const header = (
		<PageHeader
			title={ __( 'Usage', 'plume' ) }
			description={ __(
				'Credits used on the Plume service this month.',
				'plume'
			) }
			actions={
				data?.tier_label ? (
					<span className="plume-usage__period">
						{ data.tier_label }
					</span>
				) : null
			}
		/>
	);

	if ( isLoading ) {
		return (
			<Screen header={ header }>
				<p className="plume-usage__loading" role="status">
					<Loader2 size={ 20 } className="plume-spin" />{ ' ' }
					{ __( 'Loading usage…', 'plume' ) }
				</p>
			</Screen>
		);
	}

	if ( error ) {
		return (
			<Screen header={ header }>
				<div className="plume-usage__empty">{ error }</div>
			</Screen>
		);
	}

	const {
		used,
		limit,
		can_use: canUse,
		reset_at: resetAt = '',
		is_low: isLow = false,
		breakdown = null,
	} = data;

	const hasLimit = limit !== null && limit !== undefined;
	// Round once so both cards derive from the same value and always sum to 100.
	const usedPctRounded = hasLimit
		? Math.min( 100, Math.round( ( used / limit ) * 100 ) )
		: 0;

	return (
		<Screen header={ header }>
			<div className="plume-usage__stats">
				<div className="plume-usage__stat-card">
					<Zap size={ 20 } className="plume-usage__stat-icon" />
					<div className="plume-usage__stat-value">
						{ hasLimit ? usedPctRounded + '%' : '∞' }
					</div>
					<div className="plume-usage__stat-label">
						{ __( 'of quota used', 'plume' ) }
					</div>
				</div>
				<div className="plume-usage__stat-card">
					<BarChart2 size={ 20 } className="plume-usage__stat-icon" />
					<div className="plume-usage__stat-value">
						{ hasLimit ? 100 - usedPctRounded + '%' : '∞' }
					</div>
					<div className="plume-usage__stat-label">
						{ __( 'remaining', 'plume' ) }
					</div>
				</div>
				<div className="plume-usage__stat-card">
					<BarChart2 size={ 20 } className="plume-usage__stat-icon" />
					<div className="plume-usage__stat-value">
						{ hasLimit ? limit.toLocaleString() : '∞' }
					</div>
					<div className="plume-usage__stat-label">
						{ __( 'Monthly limit (credits)', 'plume' ) }
					</div>
				</div>
			</div>

			{ hasLimit && (
				<UsageQuota
					used={ used }
					limit={ limit }
					canUse={ canUse }
					resetAt={ resetAt }
					isLow={ isLow }
					breakdown={ breakdown }
				/>
			) }

			<UsageBreakdown
				breakdown={ breakdown }
				isByok={ BYOK_TIER === data.tier }
			/>
		</Screen>
	);
}

/**
 * Quota bar, credit count, reset date and, when needed, the ways forward.
 *
 * Exhausted when the Worker says so (`can_use`, kept for compatibility although
 * it is always true since 1.11.0) or when the counter has reached the limit.
 * The per-user counter never exceeds the site total the Worker enforces, so it
 * never claims exhaustion falsely.
 *
 * @param {Object}      props
 * @param {number}      props.used        Credits used this month.
 * @param {number}      props.limit       Monthly credit limit.
 * @param {boolean}     props.canUse      `can_use` from the REST response.
 * @param {string}      props.resetAt     ISO reset moment (`reset_at`).
 * @param {boolean}     props.isLow       Low-credits flag (`is_low`).
 * @param {Object|null} [props.breakdown] Site-wide `breakdown`; adds the
 *                                        "This month on this site: …" line when it has something to say.
 * @return {ReactElement}
 */
function UsageQuota( {
	used,
	limit,
	canUse,
	resetAt,
	isLow,
	breakdown = null,
} ) {
	const usedPct = Math.min( 100, ( used / limit ) * 100 );
	const exhausted = ! canUse || used >= limit;
	const producedLine = formatProducedLine( breakdown );
	const { websiteUrl = DEFAULT_WEBSITE_URL, settingsUrl = '' } =
		window.plumeData ?? {};

	return (
		<div className="plume-usage__quota">
			{ /* Native <progress>: the width is its value attribute, so
			     no inline style is needed. Named and given a text value
			     for assistive technology. */ }
			<progress
				className={ `plume-progress${
					exhausted ? ' plume-progress--exhausted' : ''
				}` }
				max={ 100 }
				value={ usedPct }
				aria-label={ __( 'Monthly credit usage', 'plume' ) }
			>
				{ Math.round( usedPct ) }%
			</progress>
			<p className="plume-usage__quota-text">
				{ sprintf(
					/* translators: 1: credits used, 2: monthly credit limit. */
					__( '%1$s of %2$s credits used', 'plume' ),
					used.toLocaleString(),
					limit.toLocaleString()
				) }
			</p>
			{ resetAt && (
				<p className="plume-usage__reset">
					{ formatCreditsReset( resetAt ) }
				</p>
			) }
			{ producedLine && (
				<p className="plume-usage__produced">{ producedLine }</p>
			) }
			{ exhausted && (
				<div className="plume-usage__exhausted">
					<p className="plume-usage__exhausted-text">
						{ ALL_CREDITS_USED_MESSAGE }
					</p>
					<CreditActions
						websiteUrl={ websiteUrl }
						screen="usage"
						settingsUrl={ settingsUrl }
						placement={ null }
					/>
				</div>
			) }
			{ isLow && ! exhausted && (
				<p className="plume-usage__actions">
					<CreditActions
						websiteUrl={ websiteUrl }
						screen="usage"
						settingsUrl={ settingsUrl }
						placement={ null }
						utmContent="low_credits"
						compact
					/>
				</p>
			) }
		</div>
	);
}
