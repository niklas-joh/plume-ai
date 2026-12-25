import { __ } from '@wordpress/i18n';
import Screen from '../../shared/Screen';
import { AlsoInPlume } from './HomeLaunch';
import OwnKeyNotice from './OwnKeyNotice';
import PlumeLogo from '../../shared/PlumeLogo';

/**
 * What the chat address shows while the Chat feature is switched off. Nothing
 * is requested.
 *
 * @return {ReactElement} The screen.
 *
 * @example
 * <ChatOff />
 */
export default function ChatOff() {
	const {
		settingsUrl = '',
		links = {},
		connection = {},
	} = window.plumeData ?? {};

	return (
		<Screen
			className="plume-home-screen"
			header={
				<header className="plume-home-header">
					<PlumeLogo />
					{ /* Product name, deliberately not translated. */ }
					<h1 className="plume-home-header__title">Plume</h1>
				</header>
			}
		>
			<div className="plume-home-column">
				<OwnKeyNotice
					notice={ connection.ownKeyNotice }
					settingsUrl={ settingsUrl }
				/>
				<p>{ __( 'Chat is turned off.', 'plume' ) }</p>
				{ settingsUrl && (
					<p>
						<a
							className="plume-home-link"
							href={ `${ settingsUrl }&tab=features` }
						>
							{ __(
								'Turn it on under Settings, Features',
								'plume'
							) }
						</a>
					</p>
				) }
				<AlsoInPlume links={ links } />
			</div>
		</Screen>
	);
}
