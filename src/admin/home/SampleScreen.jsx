import { useCallback, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import Screen from '../../shared/Screen';
import PlumeLogo from '../../shared/PlumeLogo';
import { offersConnectionChoice } from '../../shared/ConnectionChoice';
import { PHONE_LAYOUT_QUERY, useMediaQuery } from '../utils/useMediaQuery';
import { designs } from '../components/Design/designs';
import SampleFrame from '../components/Design/SampleFrame';
import { PROMPT_PARAM } from '../components/Chat/promptFromUrl';
import { STARTER_PARAM, WRITE_POST } from '../components/Chat/starterFromUrl';
import ConnectScreen from './ConnectScreen';

/**
 * Address of the connection card, keeping what the person asked to do next.
 * `connect` is what skips the sample.
 *
 * @param {Object} extra Arguments the chat screen reads once connected.
 * @return {string} Address.
 */
function connectUrl( extra ) {
	const url = new URL( 'admin.php', window.location.href );
	url.search = new URLSearchParams( {
		page: 'plume',
		connect: '1',
		...extra,
	} ).toString();
	return url.toString();
}

/**
 * What the next screen will ask.
 *
 * @param {Object} connection `plumeData.connection`.
 * @return {string} One sentence.
 */
export function nextStep( connection ) {
	if ( connection.paidPlan || connection.creditsRefused ) {
		return __( 'Next, you choose how Plume connects.', 'plume' );
	}
	return offersConnectionChoice( connection )
		? sprintf(
				/* translators: %d: number of free credits a month. */
				__(
					'Next, you choose how Plume connects: %d free credits a month, or your own Claude account.',
					'plume'
				),
				connection.freeCredits
			)
		: sprintf(
				/* translators: %d: number of free credits a month. */
				__(
					'Next, you connect Plume and get %d free credits a month.',
					'plume'
				),
				connection.freeCredits
			);
}

/**
 * The first screen of a new site where the sample is switched on: a sample page
 * in its own theme, in each page design, before anything is asked. A design that
 * cannot be shown well is left out, and where none can, the connection card
 * takes the screen's place. Sends and saves nothing.
 *
 * Reads `plumeData.samples` and `plumeData.connection`.
 *
 * @return {ReactElement} The screen.
 *
 * @example
 * <SampleScreen />
 */
export default function SampleScreen() {
	const { samples = [], connection = {} } = window.plumeData ?? {};
	const isPhone = useMediaQuery( PHONE_LAYOUT_QUERY );
	const [ failed, setFailed ] = useState( [] );
	const [ loaded, setLoaded ] = useState( [] );
	// Stable, so that a load timeout is not restarted by a render.
	const fail = useCallback(
		( look ) => setFailed( ( before ) => [ ...before, look ] ),
		[]
	);
	const done = useCallback(
		( look ) => setLoaded( ( before ) => [ ...before, look ] ),
		[]
	);
	const shown = samples.filter( ( { look } ) => ! failed.includes( look ) );

	if ( ! shown.length ) {
		return <ConnectScreen />;
	}

	const several = shown.length > 1;
	const names = designs();
	const drawing = shown.some( ( { look } ) => ! loaded.includes( look ) );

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
			<div
				className={ `plume-home-column plume-sample${
					several ? ' plume-sample--several' : ''
				}` }
			>
				<div className="plume-home-intro">
					<h2 className="plume-home-heading plume-sample__heading">
						{ __(
							'Here is what Plume could make for your site',
							'plume'
						) }
					</h2>
					<p>
						{ several
							? __(
									'The same sample home page in different designs, drawn in your own theme. Plume has sent nothing and saved nothing.',
									'plume'
								)
							: __(
									'A sample home page, drawn in your own theme. Plume has sent nothing and saved nothing.',
									'plume'
								) }
					</p>
				</div>

				<p className="screen-reader-text" role="status">
					{ drawing
						? _n(
								'Drawing your sample page…',
								'Drawing your sample pages…',
								shown.length,
								'plume'
							)
						: '' }
				</p>
				<div className="plume-sample__cards">
					{ shown.map( ( { look, url } ) => (
						<SampleFrame
							key={ look }
							look={ look }
							url={ url }
							name={
								several
									? names.find(
											( { value } ) => value === look
										)?.label
									: ''
							}
							isPhone={ isPhone }
							onLoaded={ done }
							onFail={ fail }
						/>
					) ) }
				</div>
				<p className="plume-home-muted">
					{ several
						? __(
								'The words and photo are examples. You can choose the design when Plume makes your page, and use pictures you have added to your media library.',
								'plume'
							)
						: __(
								'The words and photo are examples. Your own pages can use pictures you have added to your media library.',
								'plume'
							) }
				</p>

				<div className="plume-sample__actions">
					<Button
						variant="primary"
						href={ connectUrl( {
							[ PROMPT_PARAM ]: __(
								'Make a home page for my business.',
								'plume'
							),
						} ) }
					>
						{ __( 'Make one about my business', 'plume' ) }
					</Button>
					<Button
						variant="link"
						href={ connectUrl( {
							[ STARTER_PARAM ]: WRITE_POST,
						} ) }
					>
						{ __( 'I want to write a post first', 'plume' ) }
					</Button>
				</div>
				<p className="plume-home-muted">{ nextStep( connection ) }</p>
			</div>
		</Screen>
	);
}
