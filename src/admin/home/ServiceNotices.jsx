import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button, Notice } from '@wordpress/components';
import LowCreditsHint from '../../shared/LowCreditsHint';
import OutOfCreditsNotice from '../../shared/OutOfCreditsNotice';
import OwnKeyNotice from './OwnKeyNotice';
import { DEFAULT_WEBSITE_URL } from '../../shared/constants';
import { connectPlume } from './connect';
import { useChatHost } from '../components/Chat/ChatHost';

/**
 * Why Plume's service could not reach this site, with another try for an
 * administrator.
 *
 * @param {Object}   props
 * @param {string}   props.problem   Stored failure message.
 * @param {string}   [props.route]   The route the person chose, tried again as it is.
 * @param {boolean}  props.canChoose Whether the person may connect the site.
 * @param {Function} props.onReady   Called once the site is connected.
 * @return {ReactElement} The notice.
 */
function Unreachable( { problem, canChoose, route, onReady } ) {
	const [ message, setMessage ] = useState( problem );
	const [ trying, setTrying ] = useState( false );

	const tryAgain = async () => {
		setTrying( true );
		const result = await connectPlume( undefined, route || 'managed' );

		if ( result.ready ) {
			onReady();
			return;
		}
		setMessage( result.message );
		setTrying( false );
	};

	return (
		<Notice status="warning" isDismissible={ false }>
			{ message }
			{ canChoose && (
				<Button
					variant="link"
					className="plume-home-notice__action"
					onClick={ tryAgain }
					disabled={ trying }
				>
					{ __( 'Try again', 'plume' ) }
				</Button>
			) }
		</Notice>
	);
}

/**
 * What stands in the way of sending, or the low-credits hint when nothing does.
 * Shown directly above the box.
 *
 * @param {Object}   props
 * @param {Object}   [props.connection]   `plumeData.connection`.
 * @param {boolean}  props.outOfCredits   Show the out-of-credits notice instead of the hint.
 * @param {?Object}  props.creditStatus   Status for the low-credits hint.
 * @param {Function} [props.onReady]      Called once a retry connects the site. Reloads by default.
 * @param {boolean}  [props.providerGone] A send found Claude unavailable through WordPress.
 * @return {ReactElement|null} The notices.
 *
 * @example
 * <ServiceNotices connection={ window.plumeData.connection } outOfCredits={ false } creditStatus={ null } />
 */
export default function ServiceNotices( {
	connection = {},
	outOfCredits,
	creditStatus,
	onReady = () => window.location.reload(),
	providerGone = false,
} ) {
	const { screen } = useChatHost();
	const {
		websiteUrl = DEFAULT_WEBSITE_URL,
		settingsUrl = '',
		creditStatus: localised,
	} = window.plumeData ?? {};

	// Truthiness: the page data may send booleans as '1' and ''.
	const providerUnavailable =
		providerGone ||
		( !! connection.usesConnected && ! connection.providerReady );

	return (
		<>
			{ providerUnavailable && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'Claude is not available through WordPress right now.',
						'plume'
					) }
					{ connection.connectorsUrl && connection.canChoose && (
						<a
							className="plume-home-notice__action"
							href={ connection.connectorsUrl }
						>
							{ __( 'Open Connectors', 'plume' ) }
						</a>
					) }
					{ settingsUrl && (
						<a
							className="plume-home-notice__action"
							href={ settingsUrl }
						>
							{ __( 'Choose how Plume connects', 'plume' ) }
						</a>
					) }
				</Notice>
			) }
			{ connection.problem && (
				<Unreachable
					problem={ connection.problem }
					canChoose={ connection.canChoose }
					route={ connection.route }
					onReady={ onReady }
				/>
			) }
			{ connection.usesPlume && connection.regionBlocked && (
				<Notice status="warning" isDismissible={ false }>
					{ connection.regionMessage }
					{ settingsUrl && (
						<a
							className="plume-home-notice__action"
							href={ settingsUrl }
						>
							{ __( 'Open Settings', 'plume' ) }
						</a>
					) }
				</Notice>
			) }
			<OwnKeyNotice
				notice={ connection.ownKeyNotice }
				settingsUrl={ settingsUrl }
			/>
			{ outOfCredits ? (
				<OutOfCreditsNotice
					websiteUrl={ websiteUrl }
					screen={ screen }
					settingsUrl={ settingsUrl }
					resetAt={ localised?.reset_at ?? '' }
				/>
			) : (
				<LowCreditsHint status={ creditStatus } screen={ screen } />
			) }
		</>
	);
}
