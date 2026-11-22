import { __, sprintf } from '@wordpress/i18n';
import { recordUpgradeClick } from '../../shared/telemetry';
import { formatCreditsReset } from '../../shared/credits';

/**
 * Contextual status banner shown at the top of the dashboard.
 *
 * Renders nothing when `bannerState` is `'none'`. Shows a warning when this
 * month's credits are nearly used (any tier with a monthly limit), or an
 * error when the stored API key is invalid. Each state surfaces the
 * appropriate CTA links.
 *
 * The low-credits state offers both ways forward: the own-key route (a
 * Settings link for administrators, "ask your site administrator" for
 * everyone else, because `settingsUrl` is empty without `manage_options`)
 * and more credits.
 *
 * @param {Object}      props
 * @param {string}      props.bannerState    Current banner variant: `'none'`, `'low_credits'`, or `'invalid_key'`.
 * @param {Object}      props.urls           URL map with at least `settings` and `upgrade` keys.
 * @param {Object|null} [props.creditStatus] `{ percent_used, is_low, reset_at }` for the low-credits copy.
 * @param {string}      [props.settingsUrl]  Plume settings URL; empty for users who cannot open Settings.
 * @return {ReactElement|null}
 */
export default function StatusBanner( {
	bannerState,
	urls,
	creditStatus = null,
	settingsUrl = '',
} ) {
	if ( bannerState === 'none' ) {
		return null;
	}

	const isError = bannerState === 'invalid_key';
	const resetSentence = formatCreditsReset( creditStatus?.reset_at );

	return (
		<div
			className={ `plume-dash-banner plume-dash-banner--${
				isError ? 'error' : 'warning'
			}` }
		>
			<div className="plume-dash-banner__dot" />
			<div className="plume-dash-banner__text">
				{ isError ? (
					<>
						<strong>
							{ __(
								'Your API key appears to be invalid.',
								'plume'
							) }
						</strong>
						<span> { __( 'Check your Settings.', 'plume' ) }</span>
					</>
				) : (
					<>
						<strong>
							{ sprintf(
								/* translators: %d: percentage of this month's credits used. */
								__(
									'You’ve used %d%% of this month’s credits.',
									'plume'
								),
								creditStatus?.percent_used ?? 0
							) }
						</strong>
						{ resetSentence && <span> { resetSentence }</span> }
					</>
				) }
			</div>
			{ ! isError && (
				<div className="plume-dash-banner__actions">
					{ settingsUrl ? (
						<a href={ settingsUrl } className="plume-dash-btn">
							{ __( 'Add your own API key', 'plume' ) }
						</a>
					) : (
						<span className="plume-dash-banner__ask">
							{ __(
								'Ask your site administrator to add an API key.',
								'plume'
							) }
						</span>
					) }
					<a
						href={ urls.upgrade }
						className="plume-dash-btn plume-dash-btn--primary"
						target="_blank"
						rel="nofollow noreferrer"
						onClick={ () =>
							recordUpgradeClick(
								'dashboard_banner',
								'dashboard'
							)
						}
					>
						{ __( 'Get more credits', 'plume' ) }
					</a>
				</div>
			) }
			{ isError && (
				<div className="plume-dash-banner__actions">
					<a
						href={ urls.settings }
						className="plume-dash-btn plume-dash-btn--primary"
					>
						{ __( 'Go to Settings', 'plume' ) }
					</a>
				</div>
			) }
		</div>
	);
}
