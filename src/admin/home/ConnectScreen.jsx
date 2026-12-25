import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button, ExternalLink, Notice, Spinner } from '@wordpress/components';
import Screen from '../../shared/Screen';
import { DEFAULT_WEBSITE_URL } from '../../shared/constants';
import { withUtm } from '../../shared/telemetry';
import ConnectionChoice, {
	allowanceLine,
	offersConnectionChoice,
	writesWithSavedKey,
} from '../../shared/ConnectionChoice';
import { SCHEDULE_PARAM } from '../../shared/scheduleLink';
import { PROMPT_PARAM } from '../components/Chat/promptFromUrl';
import { STARTER_PARAM } from '../components/Chat/starterFromUrl';
import { connectPlume } from './connect';
import OwnKeyNotice from './OwnKeyNotice';
import PlumeLogo from '../../shared/PlumeLogo';

/**
 * Address of the chat screen once the site is connected. Keeps what a link put in
 * the box or chose there, and drops everything else.
 *
 * @param {string} href Current address.
 * @return {string} Address of the chat screen.
 */
function chatUrl( href ) {
	const current = new URL( href );
	const next = new URL( current.pathname, current.origin );
	next.searchParams.set( 'page', 'plume' );

	[ PROMPT_PARAM, STARTER_PARAM, SCHEDULE_PARAM ].forEach( ( name ) => {
		const value = current.searchParams.get( name );
		if ( value ) {
			next.searchParams.set( name, value );
		}
	} );
	return next.toString();
}

/**
 * What Plume does, said before the choice. Pages are named only where this
 * person can have one made.
 *
 * @param {boolean} hasTwoChoices Whether there is more than one connection to pick.
 * @param {boolean} canMakePage   `plumeData.canMakePage`.
 * @return {string} One or two sentences.
 */
export function introLine( hasTwoChoices, canMakePage ) {
	if ( canMakePage ) {
		return hasTwoChoices
			? __(
					'Plume makes pages and writes posts on your site. First, choose how it reaches an AI model.',
					'plume'
				)
			: __(
					'Plume makes pages and writes posts on your site, using Plume credits to reach an AI model.',
					'plume'
				);
	}
	return hasTwoChoices
		? __(
				'Plume writes and improves posts on your site. First, choose how it reaches an AI model.',
				'plume'
			)
		: __(
				'Plume writes and improves posts on your site, using Plume credits to reach an AI model.',
				'plume'
			);
}

/**
 * The first card: how Plume reaches an AI model (the provider set up in WordPress
 * where that applies, or Plume credits), and the answer about usage statistics.
 * Nothing is requested until a button is pressed.
 *
 * It is also shown when the key or Ollama that wrote the site's text has gone
 * (`connection.mustChoose`). Then, and for a site still writing with a saved key,
 * nothing is preselected.
 *
 * Reads `plumeData.connection`. Only an administrator gets buttons.
 *
 * @param {Object}   props
 * @param {Function} [props.navigate] Loads an address. Defaults to `window.location.assign`.
 * @return {ReactElement} The screen.
 *
 * @example
 * <ConnectScreen />
 */
export default function ConnectScreen( {
	navigate = ( url ) => window.location.assign( url ),
} ) {
	const data = window.plumeData ?? {};
	const connection = data.connection ?? {};
	const [ saving, setSaving ] = useState( false );
	const [ failure, setFailure ] = useState( null );
	const offersChoice = offersConnectionChoice( connection );
	const waiting = Boolean( connection.mustChoose );
	const savedKey = writesWithSavedKey( connection );
	const [ route, setRoute ] = useState( () => {
		if ( ! offersChoice ) {
			return 'managed';
		}
		if ( waiting || savedKey ) {
			return '';
		}
		if ( connection.providerReady ) {
			return 'connected';
		}
		return connection.creditsRefused ? '' : 'managed';
	} );
	const statusRef = useRef( null );
	// The statistics answer, so that "Try again" sends it too.
	const shareRef = useRef();

	// The pressed button is disabled while saving, so focus moves to the status.
	useEffect( () => {
		if ( saving ) {
			statusRef.current?.focus();
		}
	}, [ saving ] );

	const connect = async ( share ) => {
		shareRef.current = share;
		setSaving( true );
		const { ready, message } = await connectPlume( share, route );

		if ( ready ) {
			navigate( chatUrl( window.location.href ) );
			return;
		}

		setFailure( { message } );
		setSaving( false );
	};

	const usesOwnDefault = ! connection.usesPlume && ! waiting && ! savedKey;
	const hasTwoChoices =
		offersChoice &&
		Boolean(
			connection.providerReady || savedKey || connection.creditsRefused
		);
	const connectNote = hasTwoChoices
		? __( 'Both start Plume with the connection you chose.', 'plume' )
		: __( 'Both start Plume with Plume credits.', 'plume' );
	const privacyUrl = withUtm(
		`${ data.websiteUrl || DEFAULT_WEBSITE_URL }/privacy-policy`,
		'onboarding',
		'first_card'
	);

	let actions = null;
	if ( ! failure ) {
		actions = connection.askUsage ? (
			<>
				<p>
					{ __(
						'Help improve Plume by sharing anonymous usage statistics. Never your content or site address.',
						'plume'
					) }
				</p>
				<Button
					variant="primary"
					className="plume-connect__button"
					disabled={ saving || ! route }
					onClick={ () => connect( true ) }
				>
					{ __( 'Accept and share', 'plume' ) }
				</Button>
				<Button
					className="plume-connect__button plume-connect__button--quiet"
					disabled={ saving || ! route }
					onClick={ () => connect( false ) }
				>
					{ __( 'Skip and continue', 'plume' ) }
				</Button>
				<p className="plume-home-muted plume-connect__note">
					{ connectNote }
				</p>
			</>
		) : (
			<Button
				variant="primary"
				className="plume-connect__button"
				disabled={ saving || ! route }
				onClick={ () => connect() }
			>
				{ __( 'Continue', 'plume' ) }
			</Button>
		);
	}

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
				<div className="plume-home-intro">
					<h2 className="plume-home-heading">
						{ waiting
							? __( 'Choose how Plume connects', 'plume' )
							: __( 'Welcome to Plume', 'plume' ) }
					</h2>
					<p className="plume-home-muted">
						{ waiting &&
							__(
								'The key or server Plume was writing with is no longer available. Choose a connection to carry on.',
								'plume'
							) }
						{ ! waiting &&
							introLine( hasTwoChoices, data.canMakePage ) }
						{ connection.askUsage && ! waiting && (
							<>
								{ ' ' }
								{ __(
									'Plume sends nothing until you choose.',
									'plume'
								) }
							</>
						) }
					</p>
				</div>

				{ /* No link: the choice the notice speaks of is on this screen. */ }
				<OwnKeyNotice notice={ connection.ownKeyNotice } />

				{ ! connection.canChoose ? (
					<p>
						{ waiting
							? __(
									'An administrator needs to choose how Plume connects.',
									'plume'
								)
							: __(
									'An administrator needs to connect Plume before you can use it.',
									'plume'
								) }
					</p>
				) : (
					<>
						<section className="plume-connect__route">
							{ offersChoice ? (
								<ConnectionChoice
									label={
										waiting
											? __(
													'How Plume connects',
													'plume'
												)
											: __(
													'Choose how Plume connects',
													'plume'
												)
									}
									selected={ route }
									onChange={ setRoute }
									connection={ connection }
									disabled={ saving }
								/>
							) : (
								<>
									<h3 className="plume-connect__subheading">
										{ __( 'How Plume connects', 'plume' ) }
									</h3>
									<p>
										<strong>
											{ __( 'Plume credits', 'plume' ) }
										</strong>{ ' ' }
										<span className="plume-home-badge">
											{ __( 'No key needed', 'plume' ) }
										</span>
									</p>
									<p className="plume-home-muted">
										{ allowanceLine( connection ) }
									</p>
								</>
							) }
							{ connection.usesPlume && connection.hasOwnKey && (
								<p className="plume-home-muted">
									{ __(
										'Already have an API key?',
										'plume'
									) }{ ' ' }
									<a href={ data.settingsUrl }>
										{ __(
											'Choose that provider as your default in Settings',
											'plume'
										) }
									</a>
								</p>
							) }
							{ savedKey && ! waiting && (
								<p className="plume-home-muted">
									{ 'ollama' === connection.ownWriter
										? __(
												'Choosing a connection stops Plume using your Ollama server. You can go back to it in Settings.',
												'plume'
											)
										: __(
												'Choosing a connection stops Plume using your saved key. You can go back to it in Settings.',
												'plume'
											) }
								</p>
							) }
							{ waiting && (
								<p className="plume-home-muted">
									<a href={ data.settingsUrl }>
										{ __(
											'Or put your key or server address back in Settings, and Plume carries on as before.',
											'plume'
										) }
									</a>
								</p>
							) }
							{ usesOwnDefault && (
								<p className="plume-home-muted">
									{ __(
										'Your default AI provider stays as it is. To spend Plume credits, choose a default provider without its own key in Settings.',
										'plume'
									) }
								</p>
							) }
						</section>

						<div className="plume-connect__choose">
							{ actions }
							<div
								role="status"
								tabIndex={ -1 }
								ref={ statusRef }
								className="plume-connect__status"
							>
								{ saving && (
									<p>
										<Spinner />
										{ __(
											'Connecting your site. This can take half a minute.',
											'plume'
										) }
									</p>
								) }
								{ ! saving && failure && (
									<Notice
										status="warning"
										isDismissible={ false }
									>
										{ failure.message }
									</Notice>
								) }
							</div>
							{ failure && (
								<Button
									variant="primary"
									className="plume-connect__button"
									disabled={ saving }
									onClick={ () =>
										connect( shareRef.current )
									}
								>
									{ __( 'Try again', 'plume' ) }
								</Button>
							) }
							<p className="plume-connect__note">
								<ExternalLink href={ privacyUrl }>
									{ __( 'What is sent, and where', 'plume' ) }
								</ExternalLink>
							</p>
						</div>
					</>
				) }
			</div>
		</Screen>
	);
}
