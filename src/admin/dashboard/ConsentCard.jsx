import { useState, useEffect, useRef, useId } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { DEFAULT_WEBSITE_URL } from '../../shared/constants';
import { withUtm } from '../../shared/telemetry';

/**
 * Save the usage-sharing choice through POST /settings.
 *
 * A failed save is swallowed: the option then stays `'unset'`, so the card is
 * shown again on the next visit.
 *
 * @param {string} restUrl Base REST URL of the plugin namespace.
 * @param {string} nonce   REST nonce for the `X-WP-Nonce` header.
 * @param {string} value   `'yes'` or `'no'`.
 * @param {string} source  Where the choice was made: `'onboarding'` or `'dashboard'`.
 * @return {Promise<void>} Resolves once the request has finished, also when it failed.
 *
 * @example
 * await saveConsent( restUrl, nonce, 'yes', 'dashboard' );
 */
export function saveConsent( restUrl, nonce, value, source ) {
	return window
		.fetch( `${ restUrl }/settings`, {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': nonce,
			},
			body: JSON.stringify( {
				telemetry_consent: value,
				telemetry_source: source,
			} ),
		} )
		.catch( () => {} );
}

/**
 * Opt-in card for usage sharing, shown in onboarding step 1 and on the dashboard
 * until the site owner has chosen.
 *
 * Neither choice is pre-selected and nothing has focus on load, because consent
 * must be an active choice (WordPress.org guideline 7, GDPR); nothing is sent
 * before "Share statistics" is pressed. After a choice the clicked button
 * unmounts, so the status message takes focus and is announced instead.
 *
 * @param {Object}   props
 * @param {Function} props.onChoose  Called with `'yes'` or `'no'`.
 * @param {string}   props.placement `'onboarding'` or `'dashboard'`: sets the UTM medium
 *                                   of the "Learn more" link and the heading level
 *                                   (h3 under the onboarding step's h2, h2 on the dashboard).
 * @return {ReactElement}
 *
 * @example
 * <ConsentCard
 * 	placement="dashboard"
 * 	onChoose={ ( value ) => saveConsent( restUrl, nonce, value, 'dashboard' ) }
 * />
 */
export default function ConsentCard( { onChoose, placement } ) {
	const [ chosen, setChosen ] = useState( false );
	const statusRef = useRef( null );
	const headingId = useId();
	const Heading = 'dashboard' === placement ? 'h2' : 'h3';

	useEffect( () => {
		if ( chosen && statusRef.current ) {
			statusRef.current.focus();
		}
	}, [ chosen ] );

	const choose = ( value ) => {
		setChosen( true );
		onChoose( value );
	};

	return (
		<section className="plume-ob-consent" aria-labelledby={ headingId }>
			<Heading
				id={ headingId }
				className="plume-ob-choice__title plume-ob-consent__title"
			>
				{ __( 'Help improve Plume', 'plume' ) }
			</Heading>
			<p className="plume-ob-choice__desc">
				{ __(
					'Share usage statistics, such as which features you use and where setup or AI requests fail. They don’t include your site address or content. You can change this in Settings at any time.',
					'plume'
				) }
			</p>
			<p className="plume-ob-choice__desc">
				<a
					href={ withUtm(
						DEFAULT_WEBSITE_URL + '/privacy-policy',
						placement,
						'usage_sharing'
					) }
					target="_blank"
					rel="noopener noreferrer"
				>
					{ __( 'Learn more', 'plume' ) }
					<span className="screen-reader-text">
						{ __( '(opens in a new tab)', 'plume' ) }
					</span>
				</a>
			</p>
			<div role="status" ref={ statusRef } tabIndex={ -1 }>
				{ chosen &&
					__(
						'Thanks. You can change this in Settings → Features.',
						'plume'
					) }
			</div>
			{ ! chosen && (
				<div className="plume-ob-consent__actions">
					<button
						type="button"
						className="plume-dash-btn plume-dash-btn--primary"
						onClick={ () => choose( 'yes' ) }
					>
						{ __( 'Share statistics', 'plume' ) }
					</button>
					<button
						type="button"
						className="plume-dash-btn"
						onClick={ () => choose( 'no' ) }
					>
						{ __( 'No thanks', 'plume' ) }
					</button>
				</div>
			) }
		</section>
	);
}
