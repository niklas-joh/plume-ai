import { __ } from '@wordpress/i18n';
import { recordUpgradeClick, withUtm } from './telemetry';
import './out-of-credits.css';

/**
 * The two ways past a credit limit: the site's own API key (free), and more credits.
 *
 * Administrators get a link to Settings, where the own-key route costs nothing.
 * Users who cannot open Settings (`settingsUrl` is empty without
 * `manage_options`) are asked to have their administrator add a key instead of
 * being sent to a "not allowed" page. Everyone gets the pricing link.
 *
 * `plumeData.ownKeyEnding` changes the words. Where new Claude keys are no
 * longer taken (`useConnector`), the free way is the site's own Claude account
 * through WordPress. On a WordPress too old for the next major version,
 * `needsUpdate` is shown beside the pricing link.
 *
 * For pictures (`pictures`) the free way is another picture AI, since a Claude
 * account makes none.
 *
 * The pricing link carries UTM tags naming the screen. A click records an
 * opt-in `upgrade_click` event only when `placement` is set, because the
 * placement values are a fixed list mirrored in the Worker's event schema.
 *
 * @param {Object}      props
 * @param {string}      props.websiteUrl    Marketing-site base URL (no trailing slash).
 * @param {string}      props.screen        `'chat'`, `'editor'`, `'images'`, `'seo'`, `'usage'` or `'dashboard'` (UTM medium).
 * @param {string}      [props.settingsUrl] Non-empty only for `manage_options`; empty shows "ask your administrator".
 * @param {string|null} [props.placement]   Telemetry placement for `upgrade_click`; null tags UTMs only and records no event.
 * @param {string}      [props.utmContent]  UTM content (default `'out_of_credits'`).
 * @param {boolean}     [props.pictures]    True when the credits were for pictures.
 * @param {boolean}     [props.compact]     Text links only (hint) instead of a link and a primary button (notice).
 * @return {ReactElement}
 *
 * @example
 * <CreditActions
 *     websiteUrl={ websiteUrl }
 *     screen="chat"
 *     settingsUrl={ settingsUrl }
 *     placement="out_of_credits"
 * />
 */
export default function CreditActions( {
	websiteUrl,
	screen,
	settingsUrl = '',
	placement = null,
	utmContent = 'out_of_credits',
	pictures = false,
	compact = false,
} ) {
	const { useConnector, needsUpdate } = window.plumeData?.ownKeyEnding ?? {};

	let ownWay = useConnector
		? __(
				'Use your own Claude account through WordPress (no Plume credits, Anthropic bills you)',
				'plume'
			)
		: __( 'Use your own API key (free)', 'plume' );
	let askFor = useConnector
		? __(
				'Ask your site administrator to connect Claude in WordPress.',
				'plume'
			)
		: __( 'Ask your site administrator to add an API key.', 'plume' );
	if ( pictures ) {
		ownWay = __( 'Use another picture AI', 'plume' );
		askFor = __(
			'Ask your site administrator to choose another picture AI.',
			'plume'
		);
	}

	return (
		<span
			className={ `plume-credit-actions${
				compact ? ' plume-credit-actions--compact' : ''
			}` }
		>
			{ settingsUrl ? (
				<a
					href={ settingsUrl }
					className="plume-credit-actions__own-key"
				>
					{ ownWay }
				</a>
			) : (
				<span className="plume-credit-actions__ask">{ askFor }</span>
			) }
			<a
				href={ withUtm(
					`${ websiteUrl }/pricing`,
					screen,
					utmContent
				) }
				className={
					compact
						? 'plume-credit-actions__more'
						: 'button button-primary plume-credit-actions__more'
				}
				onClick={ () => {
					if ( placement ) {
						recordUpgradeClick( placement, screen );
					}
				} }
			>
				{ compact
					? __( 'Get more credits', 'plume' )
					: __( 'Get more credits →', 'plume' ) }
			</a>
			{ needsUpdate && (
				<span className="plume-credit-actions__update">
					{ needsUpdate }
				</span>
			) }
		</span>
	);
}
