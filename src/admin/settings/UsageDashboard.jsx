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
	USAGE_ROUTE,
	BYOK_TIER,
} from '../../shared/constants';
import { formatProducedLine } from '../../shared/usageBreakdown';
import UsageBreakdown from './UsageBreakdown';

/**
 * Monthly credit usage stats fetched from the REST API.
 *
 * Displays used, remaining, and monthly limit counts with a proportional
 * progress bar. When no limit applies (unlimited tier), the bar is hidden
 * and remaining shows ∞. The bar turns red when the limit is exhausted.
 * The quota card shows the reset date and, when credits are low or used up,
 * the ways forward. Below it, the site-wide breakdown by feature.
 *
 * @param {Object}   props
 * @param {Function} [props.onReady] Called once the figures, or a message in their place, are shown.
 * @return {ReactElement}
 */
export default function UsageDashboard( { onReady } ) {
	const [ data, setData ] = useState( null );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ error, setError ] = useState( null );

	useEffect( () => {
		apiFetch( { path: USAGE_ROUTE } )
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

	useEffect( () => {
		if ( ! isLoading ) {
			onReady?.();
		}
	}, [ isLoading, onReady ] );

	if ( isLoading ) {
		return (
			<p className="plume-usage__loading" role="status">
				<Loader2 size={ 20 } className="plume-spin" />{ ' ' }
				{ __( 'Loading usage…', 'plume' ) }
			</p>
		);
	}

	if ( error ) {
		return <div className="plume-usage__empty">{ error }</div>;
	}

	const {
		used,
		limit,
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
		<>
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
					resetAt={ resetAt }
					isLow={ isLow }
					breakdown={ breakdown }
				/>
			) }

			<UsageBreakdown
				breakdown={ breakdown }
				isByok={ BYOK_TIER === data.tier }
			/>
		</>
	);
}

/**
 * Quota bar, credit count, reset date and, when needed, the ways forward.
 *
 * Exhausted when the count has reached the limit. `used` is the site-wide total
 * the Worker last reported this month (#1107).
 *
 * @param {Object}      props
 * @param {number}      props.used        Credits used this month.
 * @param {number}      props.limit       Monthly credit limit.
 * @param {string}      props.resetAt     ISO reset moment (`reset_at`).
 * @param {boolean}     props.isLow       Low-credits flag (`is_low`).
 * @param {Object|null} [props.breakdown] Site-wide `breakdown`; adds the
 *                                        "This month on this site: …" line when it has something to say.
 * @return {ReactElement}
 */
function UsageQuota( { used, limit, resetAt, isLow, breakdown = null } ) {
	const usedPct = Math.min( 100, ( used / limit ) * 100 );
	const exhausted = used >= limit;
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
						placement="out_of_credits"
					/>
				</div>
			) }
			{ isLow && ! exhausted && (
				<p className="plume-usage__actions">
					<CreditActions
						websiteUrl={ websiteUrl }
						screen="usage"
						settingsUrl={ settingsUrl }
						placement="low_credits"
						utmContent="low_credits"
						compact
					/>
				</p>
			) }
		</div>
	);
}
