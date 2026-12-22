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
import PageHeader from '../../shared/PageHeader';
import Screen from '../../shared/Screen';
import { formatProducedLine } from '../../shared/usageBreakdown';
import UsageBreakdown from './UsageBreakdown';

/**
 * Admin page showing monthly credit usage stats fetched from the REST API.
 *
 * Displays used, remaining, and monthly limit counts with a proportional
 * progress bar. When no limit applies (unlimited tier), the bar is hidden
 * and remaining shows ∞. The bar turns red when the limit is exhausted.
 * The quota card shows the reset date and, when credits are low or used up,
 * the ways forward. Below it, the site-wide breakdown by feature.
 *
 * When chat runs on the AI provider connected in WordPress there are no credits
 * to show: the screen says so, links to the choice and requests nothing.
 *
 * @return {ReactElement}
 */
export default function UsageDashboard() {
	// Truthiness: the page data may send booleans as '1' and ''.
	const usesConnected = !! window.plumeData?.connection?.usesConnected;
	const [ data, setData ] = useState( null );
	const [ isLoading, setIsLoading ] = useState( ! usesConnected );
	const [ error, setError ] = useState( null );

	useEffect( () => {
		if ( usesConnected ) {
			return;
		}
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
	}, [ usesConnected ] );

	// The address may name the plan section below, which what loads here pushes down.
	useEffect( () => {
		if ( ! isLoading && '#plume-plan' === window.location.hash ) {
			document.getElementById( 'plume-plan' )?.scrollIntoView();
		}
	}, [ isLoading ] );

	const header = (
		<PageHeader
			title={ __( 'Plan and usage', 'plume' ) }
			description={
				usesConnected
					? undefined
					: __(
							'Credits used on the Plume service this month.',
							'plume'
						)
			}
			actions={
				data?.tier_label ? (
					<span className="plume-usage__period">
						{ data.tier_label }
					</span>
				) : null
			}
		/>
	);

	if ( usesConnected ) {
		const settingsUrl = window.plumeData?.settingsUrl;
		return (
			<Screen header={ header }>
				<p className="plume-usage__connected">
					{ __(
						'Using your WordPress AI provider. It bills you, and no Plume credits are used.',
						'plume'
					) }
				</p>
				{ settingsUrl && (
					<p className="plume-usage__connected">
						<a href={ settingsUrl }>
							{ __( 'Choose how Plume connects', 'plume' ) }
						</a>
					</p>
				) }
			</Screen>
		);
	}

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
 * `used` is the higher of the user's own counter and the site-wide total the
 * Worker last reported (#1107), so it never exceeds the total the Worker
 * enforces and never claims exhaustion falsely.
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
