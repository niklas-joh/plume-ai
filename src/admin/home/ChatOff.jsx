import { __ } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import Screen from '../../shared/Screen';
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
	const { settingsUrl = '', connection = {} } = window.plumeData ?? {};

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
						<Button
							variant="secondary"
							__next40pxDefaultSize
							href={ `${ settingsUrl }&tab=features` }
						>
							{ __(
								'Turn it on under Settings, Features',
								'plume'
							) }
						</Button>
					</p>
				) }
			</div>
		</Screen>
	);
}
